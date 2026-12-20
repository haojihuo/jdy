<?php

namespace App\Jobs;

use App\Models\HsPipelineRun;
use App\Pipeline\PipelineOrchestrator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * 跑一次代码生成流水线（规格 → 后端 → 前端 → 装配 → 自检 → 沙箱 → 交付）。
 * 编排器自己按 hardsys.pipeline.time_budget（默认 90 分钟）决定要不要开下一步；这里的 2 小时超时只是兜底，
 * 真被 worker 杀掉时 failed() 把 run 标 failed（工作台可「从这一步重跑」）。
 */
class RunPipelineJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 7200;

    public int $tries = 1;

    public function __construct(public readonly int $runId) {}

    public function handle(PipelineOrchestrator $pipeline): void
    {
        $run = HsPipelineRun::query()->find($this->runId);
        if ($run !== null) {
            $pipeline->run($run);
        }
    }

    public function failed(Throwable $e): void
    {
        $run = HsPipelineRun::query()->find($this->runId);
        if ($run !== null && $run->isBusy()) {
            app(PipelineOrchestrator::class)->fail($run, '流水线任务失败：'.$e->getMessage());
        }
    }
}
