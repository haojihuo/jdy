<?php

namespace App\Billing;

use App\Infrastructure\DeepSeek\ChatResult;
use App\Models\AiUsageLedger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 每次模型调用落一行账（由 DeepSeekClient::onUsage 回调）。
 * 记账绝不能把生成打断：任何异常只记日志。
 */
final class UsageRecorder
{
    public function __construct(
        private readonly UsageContext $context,
        private readonly Points $points,
        private readonly QuotaReservations $reservations,
    ) {}

    public function record(ChatResult $result): ?AiUsageLedger
    {
        if (! $this->context->hasCompany()) {
            return null;
        }
        $usage = $result->usage;
        if ($usage->totalTokens <= 0) {
            return null;
        }

        $drained = null;
        try {
            $now = now();
            $points = $this->points->calculate($usage, $result->model);
            // 先冲预占（按「一轮」预占的动作先冲自己那一轮的，RT4-2），记下从哪几笔 billing 预留里冲的：
            // 下面落账时 AiBilling 带着预留号去 billing 记，从预留里扣，不再和还占着的预留重复算（RT4-2 复测）
            $drained = $this->reservations->drain($this->context->companyId(), (float) $points, $this->context->round()?->holds ?? []);
            $this->context->stageCommitParts($drained['parts']);
            $row = AiUsageLedger::query()->create([
                'company_id' => $this->context->companyId(),
                'user_id' => $this->context->userId(),
                'period' => QuotaService::period($now),
                'scene' => $this->context->scene(),
                'ref_type' => $this->context->refType(),
                'ref_id' => $this->context->refId(),
                'model' => mb_substr($result->model, 0, 64),
                'prompt_tokens' => $usage->promptTokens,
                'completion_tokens' => $usage->completionTokens,
                'total_tokens' => $usage->totalTokens,
                'cache_hit_tokens' => $usage->cacheHitTokens,
                'multiplier' => $this->points->multiplier($result->model),
                'points' => $points,
                'created_at' => $now,
            ]);
            Cache::forget(QuotaService::usedCacheKey($this->context->companyId(), $row->period));
            // 单次任务上限按这次请求 / 任务累计（见 QuotaGuard）
            $this->context->addSpent((float) $row->points);
            // 记完账：冲完了的预占在 billing 那边也放掉
            $this->context->takeCommitParts();
            $this->reservations->releaseDrained($this->context->companyId(), $drained);

            return $row;
        } catch (Throwable $e) {
            $this->context->takeCommitParts();
            if ($drained !== null) {
                $this->reservations->releaseDrained($this->context->companyId(), $drained);
            }
            Log::error('ai.usage.record_failed', [
                'company_id' => $this->context->companyId(),
                'scene' => $this->context->scene(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
