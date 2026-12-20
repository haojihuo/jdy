<?php

namespace App\Jobs;

use App\Services\DataFactory\FlowRunnerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * 数据流输出物化异步任务：列表页「更新数据」在 HTTP 返回 run_id 后由队列执行，
 * 避免长时间物化阻塞网关；与 {@see FlowRunnerService::processQueuedRun} 配合。
 */
class ExecuteFlowMaterializeJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public function __construct(
        public int $runId,
    ) {}

    public function handle(FlowRunnerService $runner): void
    {
        $runner->processQueuedRun($this->runId);
    }

    /**
     * 队列基础设施失败（未进入物化逻辑）时，将仍处于 pending/running 的记录置为 failed。
     */
    public function failed(?Throwable $e): void
    {
        app(FlowRunnerService::class)->markQueuedRunFailedIfStillActive($this->runId, $e);
    }
}
