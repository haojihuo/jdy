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

        try {
            $now = now();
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
                'points' => $this->points->calculate($usage, $result->model),
                'created_at' => $now,
            ]);
            Cache::forget(QuotaService::usedCacheKey($this->context->companyId(), $row->period));
            // 单次任务上限按这次请求 / 任务累计（见 QuotaGuard）
            $this->context->addSpent((float) $row->points);
            // 真实用量进账了，冲掉等量的预占（见 QuotaReservations）
            $this->reservations->settle($this->context->companyId(), (float) $row->points);

            return $row;
        } catch (Throwable $e) {
            Log::error('ai.usage.record_failed', [
                'company_id' => $this->context->companyId(),
                'scene' => $this->context->scene(),
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
