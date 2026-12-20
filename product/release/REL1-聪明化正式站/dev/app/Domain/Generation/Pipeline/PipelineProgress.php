<?php

namespace App\Domain\Generation\Pipeline;

use App\Domain\Generation\Stage;
use App\Models\AiGenSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 后台流水线往会话上写的进度。
 *
 * 浏览器不再和跑生成的那个进程直接连着：它每隔一会儿读一次这份进度，刷新页面、
 * 换个标签页、断网重连，看到的都是同一份。所以这里写的不是「日志」，而是任何时刻
 * 都能据此把界面画出来的「状态」。
 */
final class PipelineProgress
{
    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    public const ABORTED = 'aborted';

    /** 心跳超过这个间隔没动，就当跑生成的进程已经死了 */
    public const STALE_AFTER_SECONDS = 15 * 60;

    /**
     * 各阶段在总进度里的份量（合计 100）。
     *
     * 字段是真正烧时间的那一格（几十张表单并发问模型），关联和自检是纯计算，
     * 几秒钟就过；按耗时配权重，进度条走起来才匀。
     */
    private const WEIGHTS = [
        'fields' => 62,
        'relations' => 6,
        'artifacts' => 27,
        'precheck' => 5,
    ];

    /** 最多记这么多条「某一项完成」，再多前端也画不过来 */
    private const MAX_ITEMS = 300;

    private const STOPPING = '正在停止，这一段跑完就停';

    public static function queued(AiGenSession $session, ?int $userId): void
    {
        $session->update([
            'progress_json' => [
                'status' => self::QUEUED,
                'stage' => $session->stage->value,
                'stage_label' => $session->stage->label(),
                'stages' => [],
                'items' => [],
                'percent' => 0,
                'current_item' => null,
                'message' => '排队中，马上开始',
                'started_at' => Carbon::now()->toIso8601String(),
                'finished_at' => null,
                'stop_requested' => false,
                'user_id' => $userId,
            ],
            'heartbeat_at' => Carbon::now(),
        ]);
    }

    /**
     * @param  int  $total  这一格一共要做几项（表单数 / 批次数）；0 表示不按项计
     */
    public static function stageStarted(AiGenSession $session, Stage $stage, int $total = 0): void
    {
        $progress = self::current($session);
        $progress['status'] = self::RUNNING;
        $progress['stage'] = $stage->value;
        $progress['stage_label'] = $stage->label();
        $progress['message'] = '正在处理'.$stage->label();
        $progress['current_item'] = null;
        $progress['stages'][] = [
            'stage' => $stage->value,
            'label' => $stage->label(),
            'status' => 'running',
            'version' => null,
            'total' => max(0, $total),
            'done_items' => 0,
            'started_at' => Carbon::now()->toIso8601String(),
            'finished_at' => null,
        ];
        $progress['percent'] = self::percentOf($progress);

        self::save($session, $progress);
    }

    /** 这一格一共要做几项，开跑之后才知道的话补一下 */
    public static function setTotal(AiGenSession $session, Stage $stage, int $total): void
    {
        if (! self::inPipeline($session)) {
            return;
        }

        $progress = self::current($session);

        foreach ($progress['stages'] as $i => $entry) {
            if (($entry['stage'] ?? '') === $stage->value && ($entry['status'] ?? '') === 'running') {
                $progress['stages'][$i]['total'] = max(0, $total);
            }
        }

        $progress['percent'] = self::percentOf($progress);

        self::save($session, $progress);
    }

    /**
     * 某一项（一张表单的字段、一条审批流、一份打印模板）做完了。
     *
     * 前端据此在目录树上打勾、跳到那张表单、放揭示动画；刷新页面时也能从这份清单
     * 把「哪些已经好了」原样画回来。
     */
    public static function itemDone(AiGenSession $session, Stage $stage, string $key, string $name, bool $ok = true, array $meta = []): void
    {
        // 老向导 / 同步调用没有流水线进度，别凭空造一份出来
        if (! self::inPipeline($session)) {
            return;
        }

        $progress = self::current($session);

        $items = $progress['items'] ?? [];
        $items[] = [
            'stage' => $stage->value,
            'key' => $key,
            'name' => $name,
            'ok' => $ok,
            'at' => Carbon::now()->toIso8601String(),
        ] + $meta;

        if (count($items) > self::MAX_ITEMS) {
            $items = array_slice($items, -self::MAX_ITEMS);
        }

        $progress['items'] = $items;
        $progress['current_item'] = $name;

        foreach ($progress['stages'] as $i => $entry) {
            if (($entry['stage'] ?? '') === $stage->value && ($entry['status'] ?? '') === 'running') {
                $progress['stages'][$i]['done_items'] = (int) ($entry['done_items'] ?? 0) + 1;
            }
        }

        $progress['percent'] = self::percentOf($progress);

        self::save($session, $progress);
    }

    /** 后台流水线正在跑这个会话（有进度记录且还没结束） */
    private static function inPipeline(AiGenSession $session): bool
    {
        $progress = $session->progress_json;

        return is_array($progress)
            && in_array($progress['status'] ?? '', [self::QUEUED, self::RUNNING], true);
    }

    /**
     * 0~100 的总进度。
     *
     * 当前阶段之前的格子算满分，当前格按「做完几项 / 一共几项」折算，之后的算 0。
     * 阶段指针从中段开始（改动之后只重跑关联与产物）时，前面的格子同样算满 ——
     * 对用户来说那些确实已经是做好的。
     */
    private static function percentOf(array $progress): int
    {
        if (($progress['status'] ?? '') === self::DONE) {
            return 100;
        }

        $order = array_keys(self::WEIGHTS);
        $currentStage = (string) ($progress['stage'] ?? '');
        $currentIndex = array_search($currentStage, $order, true);

        if ($currentIndex === false) {
            // 不在四格之内（import / done）：整条都跑完了
            return in_array($currentStage, ['import', 'done'], true) ? 100 : 0;
        }

        $byStage = [];

        foreach ($progress['stages'] ?? [] as $entry) {
            $byStage[(string) ($entry['stage'] ?? '')] = $entry;
        }

        $percent = 0.0;

        foreach ($order as $index => $stage) {
            $weight = self::WEIGHTS[$stage];

            if ($index < $currentIndex) {
                $percent += $weight;

                continue;
            }

            if ($index > $currentIndex) {
                break;
            }

            $entry = $byStage[$stage] ?? null;

            if ($entry === null) {
                break;
            }

            if (($entry['status'] ?? '') === 'done') {
                $percent += $weight;

                break;
            }

            $total = (int) ($entry['total'] ?? 0);
            $done = (int) ($entry['done_items'] ?? 0);

            if ($total > 0) {
                $percent += $weight * min(1.0, $done / $total);
            }
        }

        return (int) min(99, floor($percent));
    }

    public static function stageDone(AiGenSession $session, Stage $stage, ?int $version): void
    {
        $progress = self::current($session);

        foreach ($progress['stages'] as $i => $entry) {
            if (($entry['stage'] ?? '') === $stage->value && ($entry['status'] ?? '') === 'running') {
                $progress['stages'][$i]['status'] = 'done';
                $progress['stages'][$i]['version'] = $version;
                $progress['stages'][$i]['finished_at'] = Carbon::now()->toIso8601String();
            }
        }

        $progress['percent'] = self::percentOf($progress);

        self::save($session, $progress);
    }

    public static function finished(AiGenSession $session, string $status, string $message): void
    {
        $progress = self::current($session);
        $progress['status'] = $status;
        $progress['message'] = $message;
        $progress['finished_at'] = Carbon::now()->toIso8601String();
        $progress['current_item'] = null;

        // 最后一格还挂着 running 的话（抛错了），一并收掉
        foreach ($progress['stages'] as $i => $entry) {
            if (($entry['status'] ?? '') === 'running') {
                $progress['stages'][$i]['status'] = $status === self::DONE ? 'done' : $status;
                $progress['stages'][$i]['finished_at'] = Carbon::now()->toIso8601String();
            }
        }

        $progress['percent'] = $status === self::DONE ? 100 : self::percentOf($progress);

        self::save($session, $progress);
    }

    /**
     * 后台任务手里的会话是旧副本，整份进度写回去会把用户刚按下的「停止」盖掉，
     * 停止键就等于没按。所以写之前锁住这一行，把库里最新的停止标记带上。
     *
     * @param  array<string, mixed>  $progress
     */
    private static function save(AiGenSession $session, array $progress): void
    {
        DB::transaction(static function () use ($session, &$progress): void {
            $fresh = AiGenSession::query()->whereKey($session->id)->lockForUpdate()->first(['id', 'progress_json'])?->progress_json;

            if (is_array($fresh) && ($fresh['stop_requested'] ?? false)) {
                $progress['stop_requested'] = true;

                if (($progress['status'] ?? '') === self::RUNNING) {
                    $progress['message'] = self::STOPPING;
                }
            }

            $session->update(['progress_json' => $progress, 'heartbeat_at' => Carbon::now()]);
        });
    }

    /** 只动停止标记，不拿旧副本盖掉后台刚写的进度 */
    public static function requestStop(AiGenSession $session): void
    {
        DB::transaction(static function () use ($session): void {
            $locked = AiGenSession::query()->whereKey($session->id)->lockForUpdate()->first();

            if ($locked === null) {
                return;
            }

            $progress = self::current($locked);
            $progress['stop_requested'] = true;

            if (self::inPipeline($locked)) {
                $progress['message'] = self::STOPPING;
            }

            $locked->update(['progress_json' => $progress]);
        });

        $session->refresh();
    }

    public static function stopRequested(AiGenSession $session): bool
    {
        return (bool) (self::current($session->refresh())['stop_requested'] ?? false);
    }

    /** 上一趟是用户按停的，后面还有没做的格子 */
    public static function stoppedByUser(AiGenSession $session): bool
    {
        $progress = $session->progress_json;

        return is_array($progress) && ($progress['status'] ?? '') === self::ABORTED;
    }

    public static function heartbeat(AiGenSession $session): void
    {
        AiGenSession::query()->whereKey($session->id)->update(['heartbeat_at' => Carbon::now()]);
    }

    /** 后台进程还活着吗（有进度、未结束、心跳没过期） */
    public static function isAlive(AiGenSession $session): bool
    {
        $progress = $session->progress_json;

        if (! is_array($progress)) {
            return false;
        }

        if (! in_array($progress['status'] ?? '', [self::QUEUED, self::RUNNING], true)) {
            return false;
        }

        $beat = $session->heartbeat_at;

        return $beat !== null && $beat->diffInSeconds(Carbon::now()) < self::STALE_AFTER_SECONDS;
    }

    /** 有进度记录、状态是排队/运行中，但心跳早就停了 */
    public static function isStale(AiGenSession $session): bool
    {
        $progress = $session->progress_json;

        if (! is_array($progress) || ! in_array($progress['status'] ?? '', [self::QUEUED, self::RUNNING], true)) {
            return false;
        }

        $beat = $session->heartbeat_at ?? $session->updated_at;

        return $beat === null || $beat->diffInSeconds(Carbon::now()) >= self::STALE_AFTER_SECONDS;
    }

    /** @return array<string, mixed> */
    public static function current(AiGenSession $session): array
    {
        $progress = $session->progress_json;

        return is_array($progress) ? $progress + ['stages' => []] : [
            'status' => self::QUEUED,
            'stage' => $session->stage->value,
            'stage_label' => $session->stage->label(),
            'stages' => [],
            'message' => '',
            'started_at' => null,
            'finished_at' => null,
            'stop_requested' => false,
        ];
    }

    /** 给 API 的形状；没跑过就是 null */
    public static function present(AiGenSession $session): ?array
    {
        $progress = $session->progress_json;

        if (! is_array($progress)) {
            return null;
        }

        return [
            'status' => (string) ($progress['status'] ?? ''),
            'stage' => (string) ($progress['stage'] ?? ''),
            'stage_label' => (string) ($progress['stage_label'] ?? ''),
            'message' => (string) ($progress['message'] ?? ''),
            'stages' => array_values($progress['stages'] ?? []),
            'items' => array_values($progress['items'] ?? []),
            'percent' => (int) ($progress['percent'] ?? 0),
            'current_item' => $progress['current_item'] ?? null,
            'started_at' => $progress['started_at'] ?? null,
            'finished_at' => $progress['finished_at'] ?? null,
            'stop_requested' => (bool) ($progress['stop_requested'] ?? false),
            'heartbeat_at' => $session->heartbeat_at?->toIso8601String(),
            'alive' => self::isAlive($session),
        ];
    }
}
