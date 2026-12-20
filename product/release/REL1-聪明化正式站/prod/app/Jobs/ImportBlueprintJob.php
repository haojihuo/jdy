<?php

namespace App\Jobs;

use App\Models\AiGenSession;
use App\Publish\AiRunClient;
use App\Publish\BlueprintImporter;
use App\Publish\BlueprintSyncer;
use App\Publish\ImportFailure;
use App\Publish\TenantWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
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

        $this->report($runs, $runId, $payload);
    }

    /** @return array<string, mixed> */
    private function runPublish(BlueprintImporter $importer, TenantWriter $writer, AiRunClient $runs, int $runId): array
    {
        $blueprint = is_array($this->claim['blueprint'] ?? null) ? $this->claim['blueprint'] : [];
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

    /** @return array<string, mixed> */
    private function runSync(BlueprintSyncer $syncer, TenantWriter $writer, int $runId): array
    {
        $appId = (int) ($this->claim['run']['system_app_id'] ?? 0);
        $current = is_array($this->claim['blueprint'] ?? null) ? $this->claim['blueprint'] : [];
        $published = is_array($this->claim['published_blueprint'] ?? null) ? $this->claim['published_blueprint'] : [];
        $idMap = is_array($this->claim['run']['id_map'] ?? null) ? $this->claim['run']['id_map'] : [];

        $payload = $syncer->sync($writer, $appId, $current, $published, $idMap)->toPayload();

        // 契约 17 · A9（AIK 集成补）：同步后把新判成自定义页面、还没建进系统的补建（与首次发布同一个发布器，失败只标「待生成」）
        $map = is_array($payload['id_map'] ?? null) ? $payload['id_map'] : $idMap;
        $columns = is_array($map['columns'] ?? null) ? array_map('intval', $map['columns']) : [];
        app(\App\Domain\CustomPage\CustomPagePublisher::class)->publishAfterSync($writer, $appId, $this->sessionId, $columns);

        return $payload;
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

        $this->report(new AiRunClient($this->companyId, $this->userId), $runId, $payload);
    }
}
