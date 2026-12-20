<?php

namespace App\Console\Commands;

use App\Models\AssistRun;
use App\Page\Assistant\EventLog;
use App\Page\Assistant\RunCloser;
use App\Page\Assistant\Runner;
use App\Page\Tenancy\CompanyContext;
use Illuminate\Console\Command;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * 页面助手的后台进程：接排队的任务，一轮一轮做。
 *
 * 由 cron 每分钟拉起（/opt/jdy2/bin/page-worker.sh，几个槽位各一把 flock 锁；一个槽位同一时刻只有一个进程）。
 * 进程活过 --seconds 以后，手上的任务做完（或者任务让出来等人）就退出，下一分钟 cron 再拉起新的——
 * 所以改了代码最多一两分钟用上，不用重启什么。一轮任务可能做十几分钟，这期间这个槽位的进程一直在，cron 那边拿不到锁就跳过。
 *
 * 排队的任务不分企业地接（按号从小到大）；接到以后在这个任务的企业里干活（CompanyContext::run），干完清掉。
 *
 * 进程没了（被杀、机器重启）的任务：别的进程看它 3 分钟没报平安，头一回放回排队接着做（做过的不重做，
 * 没执行到的工具告诉模型「没执行」），第二回记成失败（WORKER_LOST）——不会一直挂在「进行中」。
 */
class AssistWork extends Command
{
    protected $signature = 'page:assist-work {--seconds=55 : 活多久以后不再接新任务} {--once : 接一轮任务（没有就算了）做完就退出}';

    protected $description = '页面助手的后台进程：接排队的任务';

    public function handle(Runner $runner, CompanyContext $context, RunCloser $closer, EventLog $events): int
    {
        $deadline = microtime(true) + max(1, (int) $this->option('seconds'));
        $me = gethostname().':'.getmypid();
        $pollMs = max(200, (int) config('assistant.worker.poll_ms'));
        $lastReap = 0.0;

        $dbDown = false;

        do {
            try {
                if (microtime(true) - $lastReap >= 15.0) {
                    $lastReap = microtime(true);
                    $this->reap($context, $closer, $events);
                }
                $claimed = $this->claim($me);
                $dbDown = false;
            } catch (QueryException|PDOException $e) {
                // 库一时连不上（重启、升级）：不退出，隔 2 秒再连，活到点为止。
                // 12-06 实测遇到过：库重启那一下三个进程全退了，到下一分钟 cron 再拉起之前排队的任务没人接
                if ($this->option('once')) {
                    throw $e;
                }
                if (! $dbDown) {
                    $dbDown = true;
                    Log::warning('page.assistant.db_unreachable', ['error' => mb_substr($e->getMessage(), 0, 200)]);
                }
                DB::disconnect();
                sleep(2);

                continue;
            }
            if ($claimed !== null) {
                [$runId, $companyId] = $claimed;
                try {
                    $context->run($companyId, function () use ($runner, $runId): void {
                        $run = AssistRun::query()->find($runId);
                        if ($run !== null && $run->status === AssistRun::RUNNING) {
                            $runner->work($run);
                        }
                    });
                } catch (Throwable $e) {
                    // Runner 自己收尾；到这里的是连收尾都没做成的（比如库断了）。任务留给上面的 reap 处理
                    Log::error('page.assistant.worker_failed', ['run_id' => $runId, 'error' => mb_substr($e->getMessage(), 0, 500)]);
                }
            } elseif (! $this->option('once')) {
                usleep($pollMs * 1000);
            }
        } while (! $this->option('once') && microtime(true) < $deadline);

        return self::SUCCESS;
    }

    /**
     * 接一轮排队的任务：带条件地改状态，几个进程同时抢只有一个改得成。
     *
     * @return array{0: int, 1: int}|null  任务号、企业号
     */
    private function claim(string $me): ?array
    {
        for ($i = 0; $i < 3; $i++) {
            $row = DB::table('pg_assist_runs')->where('status', AssistRun::QUEUED)->orderBy('id')->first(['id', 'company_id']);
            if ($row === null) {
                return null;
            }
            $won = DB::table('pg_assist_runs')->where('id', $row->id)->where('status', AssistRun::QUEUED)->update([
                'status' => AssistRun::RUNNING,
                'worker' => mb_substr($me, 0, 64),
                'heartbeat_at' => now(),
                'updated_at' => now(),
            ]);
            if ($won === 1) {
                return [(int) $row->id, (int) $row->company_id];
            }
        }

        return null;
    }

    /** 进行中但很久没报平安的任务：头一回放回排队，再有一回记成失败 */
    private function reap(CompanyContext $context, RunCloser $closer, EventLog $events): void
    {
        $lostAfter = max(60, (int) config('assistant.worker.lost_after'));
        $maxAttempts = max(1, (int) config('assistant.worker.max_attempts'));
        $rows = DB::table('pg_assist_runs')->where('status', AssistRun::RUNNING)
            ->where(fn ($q) => $q->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', now()->subSeconds($lostAfter)))
            ->limit(20)->get(['id', 'company_id', 'heartbeat_at', 'attempts']);

        foreach ($rows as $row) {
            $again = (int) $row->attempts + 1 < $maxAttempts;
            // 带着原来的报平安时间改：这时候它要是又报了平安（只是慢，没死），这里改不成，就不动它
            $won = DB::table('pg_assist_runs')->where('id', $row->id)->where('status', AssistRun::RUNNING)
                ->where(fn ($q) => $row->heartbeat_at === null ? $q->whereNull('heartbeat_at') : $q->where('heartbeat_at', $row->heartbeat_at))
                ->update($again
                    ? ['status' => AssistRun::QUEUED, 'attempts' => (int) $row->attempts + 1, 'worker' => null, 'heartbeat_at' => null, 'activity' => null, 'updated_at' => now()]
                    : ['attempts' => (int) $row->attempts + 1, 'heartbeat_at' => now(), 'updated_at' => now()]);
            if ($won !== 1) {
                continue;
            }
            try {
                $context->run((int) $row->company_id, function () use ($row, $again, $closer, $events): void {
                    $run = AssistRun::query()->find($row->id);
                    if ($run === null) {
                        return;
                    }
                    if ($again) {
                        $events->append($run->page_id, $run->id, 'notice', ['level' => 'warning', 'text' => '后台进程中断过，接着做。']);
                    } else {
                        $closer->close($run, AssistRun::FAILED, 'WORKER_LOST', '后台进程中断了两回，这一轮没做完。已经存下来的版本还在；说一句「继续」我接着做。', true);
                    }
                });
            } catch (Throwable $e) {
                Log::error('page.assistant.reap_failed', ['run_id' => $row->id, 'error' => mb_substr($e->getMessage(), 0, 500)]);
            }
        }
    }
}
