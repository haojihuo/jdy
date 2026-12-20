<?php

namespace App\Domain\Attachments;

use App\Billing\UsageContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * 识别一份附件。用 afterResponse 派发（在 fpm 里、响应发出之后跑，不占 default 队列那唯一的 worker，
 * 免得排在一条要跑半小时的流水线后面）；前端轮询 GET sessions/{s}/context 看结果。
 * 队列钩子会在任务开跑前清掉记账上下文，这里按上传人重新设（场景：生成）。
 */
class AnalyzeAttachmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly int $attachmentId, public readonly int $companyId, public readonly ?int $userId) {}

    public function handle(AttachmentService $service, UsageContext $usage): void
    {
        $a = AiSessionAttachment::query()->where('company_id', $this->companyId)->find($this->attachmentId);
        if ($a === null || $a->status === AiSessionAttachment::STATUS_DONE) {
            return;
        }
        if (! $usage->hasCompany()) {
            $usage->set($this->companyId, $this->userId, UsageContext::SCENE_GENERATE, 'ai_session', $a->session_id);
        }
        @set_time_limit(600);
        $service->analyze($a);
    }
}
