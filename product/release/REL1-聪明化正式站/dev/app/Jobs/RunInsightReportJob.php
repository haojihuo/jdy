<?php

namespace App\Jobs;

use App\Billing\UsageContext;
use App\Insight\Report\ReportComposer;
use App\Models\AiReport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * 后台生成一份 AI 数据报告（查数 + 写作 + 渲染 Word）。
 * 失败不重试：报告页上有「重新生成」，让用户看着错误原因决定。
 */
class RunInsightReportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 600;

    /**
     * 超时即判失败（走 failed() 收尾），不再放回队列。
     * 这些任务都调过模型、扣过点数，超时后被另一个 worker 重跑只会重复花钱（审计 Z-068）。
     */
    public bool $failOnTimeout = true;

    public int $tries = 1;

    public function __construct(public readonly int $reportId) {}

    public function handle(ReportComposer $composer): void
    {
        $report = AiReport::query()->find($this->reportId);
        if ($report === null || $report->status === AiReport::STATUS_RUNNING) {
            return;
        }

        UsageContext::current()->set((int) $report->company_id, (int) $report->user_id, UsageContext::SCENE_REPORT, 'report', (int) $report->id);

        @set_time_limit(0);
        $composer->compose($report);
    }

    public function failed(Throwable $e): void
    {
        AiReport::query()->where('id', $this->reportId)->update([
            'status' => AiReport::STATUS_FAILED,
            'error' => mb_substr($e->getMessage(), 0, 1000),
            'finished_at' => now(),
        ]);
    }
}
