<?php

namespace App\Jobs;

use App\Billing\UsageContext;
use App\Models\AiTool;
use App\Models\AiToolRun;
use App\Tools\Definition\ToolDefinition;
use App\Tools\Definition\ToolDefinitionException;
use App\Tools\Runtime\ErrorText;
use App\Tools\Runtime\RunContext;
use App\Tools\Runtime\ToolException;
use App\Tools\Runtime\ToolRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * 后台跑一次工作流方式的工具（填表侧运行 / 测试台 / 单节点试运行）。
 *
 * 运行记录由控制器先建好（状态 queued），这里拿着它调 ToolRunner；成败、步骤、点数都写在运行记录上，
 * 前端轮询 GET /tools/runs/{id}。失败不重试：已经调过的模型已经记点，重跑由用户决定。
 *
 * 定义、入参、表单上下文随任务一起带过来——测试台跑的是当时的草稿，等任务执行时草稿可能已经又改了；
 * 入参不落运行记录（只存摘要），任务跑完这行队列记录就删掉了。
 */
class RunToolWorkflowJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 300;

    /**
     * 超时即判失败（走 failed() 收尾），不再放回队列。
     * 这些任务都调过模型、扣过点数，超时后被另一个 worker 重跑只会重复花钱（审计 Z-068）。
     */
    public bool $failOnTimeout = true;

    public int $tries = 1;

    /** 框架认这个属性。故意不给初值：没设过就不会写进任务参数 */
    public bool $shouldBeEncrypted;

    /**
     * @param  array<string, mixed>  $definition  已校验过的定义（ToolDefinition::toArray）
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $form  表单上下文（含绑定的补充规则）
     * @param  array<string, array<string, mixed>>  $seed
     */
    public function __construct(
        public readonly int $runId,
        public readonly array $definition,
        public readonly array $inputs,
        public readonly array $form = [],
        public readonly ?string $onlyNode = null,
        public readonly array $seed = [],
    ) {
        // 总开关开着时参数加密存：任务失败会原样留在 failed_jobs 里，里面有人填的内容。关着时不设，存的和以前一样
        if (ErrorText::on()) {
            $this->shouldBeEncrypted = true;
        }
    }

    public function handle(ToolRunner $runner): void
    {
        try {
            $this->runJob($runner);
        } catch (Throwable $e) {
            throw ErrorText::wrap($e, ErrorText::BROKEN); // 会整段记进 failed_jobs：开着时不带原话
        } finally {
            // 统一点数：受理时冻结的点，成了结算、失败退（PointsGate）
            \App\Billing\PointsGate::finishToolRun($this->runId);
        }
    }

    private function runJob(ToolRunner $runner): void
    {
        $run = AiToolRun::query()->find($this->runId);
        // 只接「排队中」的：查询接口可能已经按超时把它标成失败了
        if ($run === null || $run->status !== AiToolRun::STATUS_QUEUED) {
            return;
        }
        $tool = AiTool::query()->find($run->tool_id);
        if ($tool === null) {
            $this->markFailed($run, \App\Extensions\Wording::of('工具不存在'), 'TOOL_NOT_FOUND');

            return;
        }
        try {
            $def = ToolDefinition::fromArray($this->definition);
        } catch (ToolDefinitionException $e) {
            $this->markFailed($run, \App\Extensions\Wording::of('工具定义不合法：').$e->errors[0], 'TOOL_DEFINITION_INVALID');

            return;
        }

        // 队列 worker 是常驻进程，上一个任务的企业 / 用户还留在单例里，必须显式重设
        UsageContext::current()->set((int) $run->company_id, (int) $run->user_id, UsageContext::SCENE_TOOL, 'tool_run', (int) $run->id);

        try {
            $runner->run(
                $tool, (int) $run->tool_version, $def, $this->inputs,
                new RunContext((int) $run->company_id, (int) $run->user_id, (string) $run->kind, $this->form),
                $run, $this->onlyNode, $this->seed,
            );
        } catch (ToolException) {
            // ToolRunner 已经把失败原因写进运行记录，这里不再抛，免得队列把它当成任务异常
        } finally {
            UsageContext::current()->clear();
        }
    }

    public function failed(Throwable $e): void
    {
        $run = AiToolRun::query()->find($this->runId);
        if ($run !== null && $run->isPending()) {
            $this->markFailed($run, ErrorText::show($e, '运行中断：', ErrorText::BROKEN), 'TOOL_INTERNAL');
        }
        \App\Billing\PointsGate::finishToolRun($this->runId);
    }

    private function markFailed(AiToolRun $run, string $error, string $code): void
    {
        $run->fill([
            'status' => AiToolRun::STATUS_FAILED,
            'error' => mb_substr($error, 0, 1000),
            'error_code' => $code,
            'points' => $run->ledgerPoints(),
        ])->save();
    }
}
