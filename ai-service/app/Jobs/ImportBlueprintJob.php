<?php

namespace App\Jobs;

use App\Models\AiGenSession;
use App\Publish\AiRunClient;
use App\Publish\BlueprintImporter;
use App\Publish\BlueprintSyncer;
use App\Publish\ImportFailure;
use App\Publish\Sync\SyncJournal;
use App\Publish\Sync\SyncPlatform;
use App\Publish\TenantWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 把一份 AI 蓝图落进租户库（首次发布）或按差异同步进去（发布之后），在队列里跑。
 *
 * 以前这一趟跑在发布按钮那次 HTTP 请求里：几十张表单要几十秒到几分钟，网关的
 * 单进程 PHP 被它占着，别的请求全排在后面；浏览器那边一旦超时重试，还会再起一趟。
 * 现在控制器只负责向 ai-service 领取 run（拿到蓝图与锁），然后把活交给这里；
 * 浏览器轮询 run 的进度。
 *
 * 领取在控制器里同步做，而不是在这里：预检没过、已有一趟在跑这类拒绝要立刻
 * 回给用户，不能等排到队列才发现。
 */
class ImportBlueprintJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** 一趟发布的上限。几十张表单 + 审批流 + 报表，十分钟够；给到半小时 */
    public int $timeout = 1800;

    /**
     * 超时即判失败（走 failed() 收尾），不再放回队列。
     * 这些任务都调过模型、扣过点数，超时后被另一个 worker 重跑只会重复花钱（审计 Z-068）。
     */
    public bool $failOnTimeout = true;

    public int $tries = 1;

    /**
     * @param  'publish'|'sync'  $kind
     * @param  array<string, mixed>  $claim  ai-service 领取接口返回的 data：run / blueprint / published_blueprint
     * @param  array<string, mixed>  $options  skip_flows / skip_data_flows 等
     */
    public function __construct(
        public readonly int $sessionId,
        public readonly int $companyId,
        public readonly int $userId,
        public readonly string $kind,
        public readonly array $claim,
        public readonly array $options = [],
    ) {}

    public function handle(BlueprintImporter $importer, BlueprintSyncer $syncer): void
    {
        $runs = new AiRunClient($this->companyId, $this->userId);
        $writer = new TenantWriter($this->companyId, $this->userId);
        $runId = (int) ($this->claim['run']['id'] ?? 0);

        if ($runId <= 0) {
            Log::error('ai import job without run id', ['session_id' => $this->sessionId, 'kind' => $this->kind]);

            return;
        }

        @set_time_limit(0);

        $payload = $this->kind === 'sync'
            ? $this->runSync($syncer, $writer, $runId)
            : $this->runPublish($importer, $writer, $runs, $runId);

        // 原子同步发现同一趟已经有别的任务在跑：不回报，免得把对方的结果盖掉
        if ($payload === null) {
            return;
        }

        $this->report($runs, $runId, $payload);
    }

    /** 这一趟是不是原子同步（领取时 ai-service 说了算，见 ImportController::claimSync 的 sync 段） */
    private function isAtomicSync(): bool
    {
        return $this->kind === 'sync' && ($this->claim['sync']['mode'] ?? null) === 'atomic';
    }

    /** @return array<string, mixed> */
    private function runPublish(BlueprintImporter $importer, TenantWriter $writer, AiRunClient $runs, int $runId): array
    {
        $blueprint = self::withChoiceLiteralsFixed(is_array($this->claim['blueprint'] ?? null) ? $this->claim['blueprint'] : []);
        $idMap = is_array($this->claim['run']['id_map'] ?? null) ? $this->claim['run']['id_map'] : [];

        // 目录出来之后用户又改了系统名：蓝图里还是旧名，建系统时以用户的为准
        $session = AiGenSession::query()->where('company_id', $this->companyId)->find($this->sessionId);
        if ($session !== null && $session->name_locked && trim((string) $session->system_name) !== '') {
            $blueprint['app'] = ['name' => (string) $session->system_name] + (is_array($blueprint['app'] ?? null) ? $blueprint['app'] : []);
        }

        $outcome = $importer->import(
            $writer,
            $blueprint,
            $idMap,
            function (array $progress, array $map) use ($runs, $runId): void {
                $runs->patch($this->sessionId, $runId, $progress, $map);
            },
            [
                'skip_flows' => (bool) ($this->options['skip_flows'] ?? false),
                'skip_data_flows' => (bool) ($this->options['skip_data_flows'] ?? false),
            ],
        );

        // 「AI 托管」标记不再写进 company-service（上游没有 design-mode 接口，本实例也不改任何原子服务）：
        // 托管状态以 ai-service 自己的 session.target_system_app_id / import_runs 为准。
        return $outcome->toPayload();
    }

    /**
     * W3：老蓝图里拿选项英文 key 比较的公式（会话 42「[体检结论] = "recheck"」），落到平台前换成平台存的选项值。
     * 幂等：对得上的不动，猜不出的也不动。
     *
     * @param  array<string, mixed>  $blueprint
     * @return array<string, mixed>
     */
    public static function withChoiceLiteralsFixed(array $blueprint): array
    {
        if (! is_array($blueprint['forms'] ?? null)) {
            return $blueprint;
        }

        $repaired = \App\Domain\Generation\Contract\ChoiceLiterals::repairForms($blueprint['forms']);

        if ($repaired['fixed'] !== []) {
            Log::info('ai.formula.choice_literals_fixed', ['count' => count($repaired['fixed'])]);
            $blueprint['forms'] = $repaired['forms'];
        }

        return $blueprint;
    }

    /** @return array<string, mixed>|null */
    private function runSync(BlueprintSyncer $syncer, TenantWriter $writer, int $runId): ?array
    {
        $appId = (int) ($this->claim['run']['system_app_id'] ?? 0);
        $current = self::withChoiceLiteralsFixed(is_array($this->claim['blueprint'] ?? null) ? $this->claim['blueprint'] : []);
        $published = is_array($this->claim['published_blueprint'] ?? null) ? $this->claim['published_blueprint'] : [];
        $idMap = is_array($this->claim['run']['id_map'] ?? null) ? $this->claim['run']['id_map'] : [];

        if ($this->isAtomicSync()) {
            return $this->runAtomicSync($syncer, $writer, $runId, $appId, $current, $published, $idMap);
        }

        $payload = $syncer->sync($writer, $appId, $current, $published, $idMap)->toPayload();

        // 契约 17 · A9（AIK 集成补）：同步后把新判成自定义页面、还没建进系统的补建（与首次发布同一个发布器，失败只标「待生成」）
        $map = is_array($payload['id_map'] ?? null) ? $payload['id_map'] : $idMap;
        $columns = is_array($map['columns'] ?? null) ? array_map('intval', $map['columns']) : [];
        app(\App\Domain\CustomPage\CustomPagePublisher::class)->publishAfterSync($writer, $appId, $this->sessionId, $columns);

        return $payload;
    }

    /**
     * 原子同步（契约 43 · 7.2）：预检 → create / update / delete → 出错退回。同一趟同时只许一个任务跑。
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $published
     * @param  array<string, mixed>  $idMap
     * @return array<string, mixed>|null
     */
    private function runAtomicSync(
        BlueprintSyncer $syncer,
        TenantWriter $writer,
        int $runId,
        int $appId,
        array $current,
        array $published,
        array $idMap,
    ): ?array {
        $lock = Cache::lock(self::syncLockKey($runId), $this->timeout + 60);

        if (! $lock->get()) {
            Log::warning('ai.sync.already_running', ['session_id' => $this->sessionId, 'run_id' => $runId]);

            return null;
        }

        try {
            $outcome = $syncer->syncAtomic(
                $writer,
                new SyncPlatform($this->companyId, $this->userId),
                new SyncJournal($this->companyId, $this->sessionId, $runId),
                $appId,
                $current,
                $published,
                $idMap,
            );
            $payload = $outcome->toPayload();

            // 只有真的全改完才补建自定义页面（契约 17 · A9）；退回 / 没完成时在用系统不该再多出东西
            if ($outcome->succeeded()) {
                $columns = is_array($payload['id_map']['columns'] ?? null) ? array_map('intval', $payload['id_map']['columns']) : [];
                app(\App\Domain\CustomPage\CustomPagePublisher::class)->publishAfterSync($writer, $appId, $this->sessionId, $columns);
            }

            return $payload;
        } finally {
            $lock->release();
        }
    }

    public static function syncLockKey(int $runId): string
    {
        return 'ai-sync-run:'.$runId;
    }

    /**
     * 把结果交回 ai-service 收尾。
     *
     * ai-service 此刻挂了是最难受的情况：租户库已经写完，状态却记不上。这时只能打日志 ——
     * 重试解决不了对端宕机，回滚会把刚建好的系统删掉。
     *
     * @param  array<string, mixed>  $payload
     */
    private function report(AiRunClient $runs, int $runId, array $payload): void
    {
        try {
            $finish = $this->kind === 'sync'
                ? $runs->finishSync($this->sessionId, $runId, $payload)
                : $runs->finish($this->sessionId, $runId, $payload);
        } catch (ConnectionException $e) {
            Log::error('ai import job finish report failed', [
                'session_id' => $this->sessionId,
                'run_id' => $runId,
                'kind' => $this->kind,
                'status' => $payload['status'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($finish->failed()) {
            Log::error('ai import job finish rejected', [
                'session_id' => $this->sessionId,
                'run_id' => $runId,
                'kind' => $this->kind,
                'status' => $finish->status(),
                'body' => $finish->body(),
            ]);
        }
    }

    /**
     * 任务整个炸了（超时、致命错误）：把 run 标成失败，别让它永远「进行中」。
     */
    public function failed(?Throwable $e): void
    {
        $runId = (int) ($this->claim['run']['id'] ?? 0);

        if ($runId <= 0) {
            return;
        }

        $payload = [
            'status' => 'failed',
            'progress' => $this->claim['run']['progress'] ?? [],
            'id_map' => $this->claim['run']['id_map'] ?? [],
            'errors' => [[
                'code' => 'IMPORT_JOB_CRASHED',
                'message' => '后台落库任务异常退出：'.($e?->getMessage() ?? '未知原因'),
            ]],
        ];

        if ($this->kind === 'sync') {
            $payload['changes'] = [];
        }

        // 原子同步崩了（契约 43 · 7.2、T-C10）：先按日志把做过的退回，再报 rolled_back / incomplete；
        // 退回本身也炸了，就报 incomplete，留给「重试同步」接着退
        if ($this->isAtomicSync()) {
            $payload = $this->rollbackAfterCrash($runId, $e) ?? $payload;
        }

        $this->report(new AiRunClient($this->companyId, $this->userId), $runId, $payload);
    }

    /** @return array<string, mixed>|null */
    private function rollbackAfterCrash(int $runId, ?Throwable $e): ?array
    {
        try {
            $outcome = app(BlueprintSyncer::class)->rollbackAfterCrash(
                new TenantWriter($this->companyId, $this->userId),
                new SyncPlatform($this->companyId, $this->userId),
                new SyncJournal($this->companyId, $this->sessionId, $runId),
                (int) ($this->claim['run']['system_app_id'] ?? 0),
                is_array($this->claim['published_blueprint'] ?? null) ? $this->claim['published_blueprint'] : [],
                is_array($this->claim['run']['id_map'] ?? null) ? $this->claim['run']['id_map'] : [],
                $e?->getMessage() ?? '未知原因',
            );

            return $outcome->toPayload();
        } catch (Throwable $inner) {
            Log::error('ai.sync.crash_rollback_failed', ['session_id' => $this->sessionId, 'run_id' => $runId, 'error' => mb_substr($inner->getMessage(), 0, 300)]);

            return [
                'status' => 'incomplete',
                'sync_mode' => 'atomic',
                'phase_reached' => 'rollback',
                'changes' => [],
                'id_map' => $this->claim['run']['id_map'] ?? [],
                'errors' => [[
                    'code' => 'SYNC_INCOMPLETE',
                    'message' => '后台同步任务异常退出，退回同步前也没做完。先点「继续同步」把在用系统恢复好，再接着改。',
                ]],
            ];
        } finally {
            Cache::lock(self::syncLockKey($runId))->forceRelease();
        }
    }
}
