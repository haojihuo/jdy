<?php

namespace App\Jobs;

use App\Billing\UsageContext;
use App\Models\AiTool;
use App\Models\AiToolBatch;
use App\Models\AiToolVersion;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use App\Tools\Runtime\ErrorText;
use App\Tools\Runtime\ToolBatchRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * 后台跑一批 AI 小工具。失败不重试：前端可再开一批；单条失败不拖垮整批。
 */
class RunToolBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 1800;

    /**
     * 超时即判失败（走 failed() 收尾），不再放回队列。
     * 这些任务都调过模型、扣过点数，超时后被另一个 worker 重跑只会重复花钱（审计 Z-068）。
     */
    public bool $failOnTimeout = true;

    public int $tries = 1;

    public function __construct(public readonly int $batchId) {}

    public function handle(ToolBatchRunner $runner): void
    {
        try {
            $this->runJob($runner);
        } catch (Throwable $e) {
            throw ErrorText::wrap($e, ErrorText::BROKEN); // 会整段记进 failed_jobs：开着时不带原话
        } finally {
            // 统一点数：按成功的条数结算，失败 / 没跑的退（PointsGate）
            \App\Billing\PointsGate::finishToolBatch($this->batchId);
        }
    }

    private function runJob(ToolBatchRunner $runner): void
    {
        $batch = AiToolBatch::query()->find($this->batchId);
        if ($batch === null || $batch->status === AiToolBatch::STATUS_CANCELLED) {
            return;
        }

        $tool = AiTool::query()->find($batch->tool_id);
        if ($tool === null) {
            $batch->fill([
                'status' => AiToolBatch::STATUS_FAILED,
                'error' => \App\Extensions\Wording::of('工具不存在'),
                'finished_at' => now(),
            ])->save();

            return;
        }

        $raw = AiToolVersion::definitionOf($tool->id, (int) $batch->tool_version)
            ?? AiToolVersion::definitionOf($tool->id, (int) $tool->version);
        if ($raw === null) {
            $batch->fill([
                'status' => AiToolBatch::STATUS_FAILED,
                'error' => \App\Extensions\Wording::of('工具版本不存在'),
                'finished_at' => now(),
            ])->save();

            return;
        }

        try {
            $def = ToolDefinition::fromArray($raw);
        } catch (ToolDefinitionException $e) {
            $batch->fill([
                'status' => AiToolBatch::STATUS_FAILED,
                'error' => \App\Extensions\Wording::of('工具定义无效：').implode('；', $e->errors),
                'finished_at' => now(),
            ])->save();

            return;
        }

        UsageContext::current()->set((int) $batch->company_id, (int) $batch->user_id, UsageContext::SCENE_TOOL, 'tool_batch', (int) $batch->id);

        @set_time_limit(0);
        $runner->process($batch, $tool, $def);
    }

    public function failed(Throwable $e): void
    {
        AiToolBatch::query()->where('id', $this->batchId)->update([
            'status' => AiToolBatch::STATUS_FAILED,
            'error' => mb_substr(ErrorText::show($e, '', ErrorText::BROKEN), 0, 1000),
            'finished_at' => now(),
        ]);
        \App\Billing\PointsGate::finishToolBatch($this->batchId);
    }
}
