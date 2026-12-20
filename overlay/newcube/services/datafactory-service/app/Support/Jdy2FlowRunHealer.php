<?php

namespace App\Support;

use App\Models\DfFlow;
use App\Models\DfFlowRun;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * jdy2 审计修复 Z-084（只做缓解；overlay 新增文件）：数据流运行的心跳与僵死记录自愈。
 *
 * 上游把数据流的执行放在 php-fpm 请求里同步跑。进程中途被杀（超时、重启、OOM）后，
 * df_flow_runs 里那条记录永远停在 running，hasActiveRunForFlow 永远为真，这个数据流再也跑不了；
 * 运行锁又是固定 10 分钟过期，跑得久的任务会被第二个请求重入。
 *
 * 这里做两件事（改真队列 + 独立 worker 是根治方案，本轮不做）：
 *   - 心跳：执行期间每 30 秒刷新一次运行记录的 updated_at，并把运行锁续到 10 分钟后。
 *     触发点是执行过程中的每条 SQL 和每次出站请求（Provider 里挂的监听），不需要改各个执行器。
 *   - 自愈：判断「这个数据流是否还在跑」之前，先把超过 DF_RUN_STALE_SECONDS 没有心跳的 pending / running 记录置为失败、
 *     释放它占着的锁。由 FlowRunnerService::hasActiveRunForFlow 开头的锚点调用。
 */
final class Jdy2FlowRunHealer
{
    private const BEAT_INTERVAL = 30;

    /** 与上游 DataFactoryCacheService::LOCK_TTL 一致 */
    private const LOCK_TTL = 600;

    private static ?int $runId = null;

    private static int $flowId = 0;

    private static int $lastBeat = 0;

    private static bool $beating = false;

    private static bool $terminatingHooked = false;

    /** 物化开始前调用（FlowRunnerService::finalizeMaterializeOnRun 的锚点）。 */
    public static function begin(DfFlowRun $run): void
    {
        self::$runId = (int) $run->id;
        self::$flowId = (int) $run->flow_id;
        self::$lastBeat = time();

        // 物化抛异常时走不到 end()；请求结束时兜底清掉，免得同一个 fpm 进程处理下一个请求时还在给这条记录续命
        if (! self::$terminatingHooked) {
            self::$terminatingHooked = true;
            app()->terminating(static function (): void {
                self::end();
            });
        }
    }

    public static function end(): void
    {
        self::$runId = null;
        self::$flowId = 0;
    }

    public static function beat(): void
    {
        if (self::$runId === null || self::$beating || (time() - self::$lastBeat) < self::BEAT_INTERVAL) {
            return;
        }
        self::$beating = true; // 下面这条 UPDATE 自己也会触发 DB::listen，防重入
        try {
            self::$lastBeat = time();
            DB::table('df_flow_runs')
                ->where('id', self::$runId)
                ->whereIn('status', ['pending', 'running'])
                ->update(['updated_at' => now()]);
            // 键名与上游 DataFactoryCacheService::acquireFlowRunLock 相同
            Cache::put('df:lock:flow:'.self::$flowId.':running', self::$runId, self::LOCK_TTL);
        } catch (\Throwable) {
            // 心跳失败不能影响执行本身
        } finally {
            self::$beating = false;
        }
    }

    /** 把这个数据流下心跳超时的 pending / running 记录置为失败。 */
    public static function failStaleRuns(int $appId, int $flowId): void
    {
        $staleSeconds = (int) config('jdy2_df.run_stale_seconds', 900);
        if ($staleSeconds <= 0 || $flowId <= 0) {
            return;
        }

        try {
            $cutoff = now()->subSeconds($staleSeconds);
            $staleIds = DfFlowRun::query()
                ->where('app_id', $appId)
                ->where('flow_id', $flowId)
                ->whereIn('status', ['pending', 'running'])
                ->where('updated_at', '<', $cutoff)
                ->pluck('id')
                ->all();
            if ($staleIds === []) {
                return;
            }

            $message = "执行进程中断（超过 {$staleSeconds} 秒没有进展），已自动标记为失败，可以重新运行";
            foreach ($staleIds as $id) {
                $id = (int) $id;
                // 条件里再带一次状态和时间：两个请求同时自愈、或者那个进程其实刚刚又有了心跳，都不会误伤
                $affected = DfFlowRun::query()
                    ->where('id', $id)
                    ->whereIn('status', ['pending', 'running'])
                    ->where('updated_at', '<', $cutoff)
                    ->update([
                        'status' => 'failed',
                        'end_time' => now(),
                        'error_message' => $message,
                    ]);
                if ($affected < 1) {
                    continue;
                }

                Cache::put("df:run:{$id}:status", 'failed', 3600);
                $holder = Cache::get("df:lock:flow:{$flowId}:running");
                if ($holder !== null && (int) $holder === $id) {
                    Cache::forget("df:lock:flow:{$flowId}:running");
                }
                Log::warning('jdy2.datafactory.stale_run_failed', [
                    'run_id' => $id,
                    'flow_id' => $flowId,
                    'app_id' => $appId,
                    'stale_seconds' => $staleSeconds,
                ]);
            }

            DfFlow::query()->where('id', $flowId)->where('app_id', $appId)->where('last_run_status', 'running')->update([
                'last_run_status' => 'failed',
            ]);
        } catch (\Throwable $e) {
            Log::warning('jdy2.datafactory.stale_run_heal_failed', ['flow_id' => $flowId, 'error' => $e->getMessage()]);
        }
    }
}
