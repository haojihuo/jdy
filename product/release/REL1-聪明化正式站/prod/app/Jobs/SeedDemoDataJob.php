<?php

namespace App\Jobs;

use App\Publish\AiRunClient;
use App\Publish\DemoData\DemoDataSeeder;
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
 * 往已发布的系统里灌演示数据。
 *
 * 两种触发：发布时勾了「同时生成演示数据」（链在 ImportBlueprintJob 后面），
 * 或已发布系统上用户主动点「生成演示数据」。两种都先领一趟 kind=demo 的 run，
 * 前端拿同一个进度接口（?kind=demo）看「演示数据 3/12」。
 *
 * 领取放在这里而不是控制器：链式触发时控制器已经返回很久了；而演示数据不像
 * 发布那样有「预检没过」之类必须立刻回给用户的拒绝 —— 没发布就没有这个按钮。
 */
class SeedDemoDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** 每张表单一次 AI 往返（十几秒到一分钟）+ 几十次写入，几十张表单给到半小时 */
    public int $timeout = 1800;

    /**
     * 超时即判失败（走 failed() 收尾），不再放回队列。
     * 这些任务都调过模型、扣过点数，超时后被另一个 worker 重跑只会重复花钱（审计 Z-068）。
     */
    public bool $failOnTimeout = true;

    public int $tries = 1;

    public function __construct(
        public readonly int $sessionId,
        public readonly int $companyId,
        public readonly int $userId,
    ) {}

    public function handle(DemoDataSeeder $seeder): void
    {
        $runs = new AiRunClient($this->companyId, $this->userId);
        $writer = new TenantWriter($this->companyId, $this->userId);

        @set_time_limit(0);

        try {
            $claim = $runs->claimDemo($this->sessionId);
        } catch (ConnectionException $e) {
            Log::error('demo data claim failed: ai-service unreachable', ['session_id' => $this->sessionId, 'error' => $e->getMessage()]);

            return;
        }

        if ($claim->failed()) {
            // 典型原因：发布没成功（链式触发时上一环失败不会走到这里，但 partially_succeeded 会）
            Log::warning('demo data claim rejected', [
                'session_id' => $this->sessionId,
                'status' => $claim->status(),
                'body' => $claim->body(),
            ]);

            return;
        }

        $data = is_array($claim->json('data')) ? $claim->json('data') : [];
        $runId = (int) ($data['run']['id'] ?? 0);

        if ($runId <= 0) {
            Log::error('demo data claim without run id', ['session_id' => $this->sessionId]);

            return;
        }

        $payload = $seeder->seed(
            $runs,
            $writer,
            $this->companyId,
            $this->sessionId,
            $data,
            function (array $progress) use ($runs, $runId): void {
                $runs->patch($this->sessionId, $runId, $progress, []);
            },
        );

        $this->report($runs, $runId, $payload);
    }

    /** @param array<string, mixed> $payload */
    private function report(AiRunClient $runs, int $runId, array $payload): void
    {
        try {
            $finish = $runs->finish($this->sessionId, $runId, $payload);
        } catch (ConnectionException $e) {
            Log::error('demo data finish report failed', ['session_id' => $this->sessionId, 'run_id' => $runId, 'error' => $e->getMessage()]);

            return;
        }

        if ($finish->failed()) {
            Log::error('demo data finish rejected', [
                'session_id' => $this->sessionId,
                'run_id' => $runId,
                'status' => $finish->status(),
                'body' => $finish->body(),
            ]);
        }
    }

    public function failed(?Throwable $e): void
    {
        // 领取发生在 handle 里，这里不知道 run id；去问最近一趟 demo run 把它标掉
        $runs = new AiRunClient($this->companyId, $this->userId);

        try {
            $latest = $runs->latest($this->sessionId, 'demo');
        } catch (ConnectionException) {
            return;
        }

        $run = $latest->json('data.run');

        if (! is_array($run) || ($run['status'] ?? '') !== 'running') {
            return;
        }

        $this->report($runs, (int) $run['id'], [
            'status' => 'failed',
            'progress' => $run['progress'] ?? [],
            'errors' => [[
                'step' => 'demo',
                'object_key' => '',
                'message' => '演示数据任务异常退出：'.($e?->getMessage() ?? '未知原因'),
            ]],
        ]);
    }
}
