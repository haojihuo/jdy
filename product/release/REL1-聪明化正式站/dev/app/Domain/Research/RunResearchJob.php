<?php

namespace App\Domain\Research;

use App\Billing\UsageContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** 手动发起的一次联网调研：afterResponse 派发，前端轮询 GET sessions/{s}/context。 */
class RunResearchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public readonly int $noteId, public readonly int $companyId, public readonly ?int $userId) {}

    public function handle(ResearchService $service, UsageContext $usage): void
    {
        $note = AiResearchNote::query()->where('company_id', $this->companyId)->find($this->noteId);
        if ($note === null || $note->status !== AiResearchNote::STATUS_PENDING) {
            return;
        }
        if (! $usage->hasCompany()) {
            $usage->set($this->companyId, $this->userId, UsageContext::SCENE_GENERATE, 'ai_session', $note->session_id);
        }
        @set_time_limit(300);
        $service->run($note);
    }
}
