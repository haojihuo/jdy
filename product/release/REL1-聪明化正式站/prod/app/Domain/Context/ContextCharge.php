<?php

namespace App\Domain\Context;

use App\Billing\QuotaService;
use App\Billing\UsageContext;
use App\Models\AiUsageLedger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 按次计费（联网搜索、文件抽取）：成功后按固定点数记一行 ai_usage_ledger（契约 17 · A10）。
 * 走账本的 created 钩子交给 billing-service（AiBilling::ledgerCreated），委托归属照旧由那里处理。
 * 模型整理笔记 / 摘要的 token 由客户端 onUsage 正常记账，不在这里。记账失败只写日志。
 */
class ContextCharge
{
    public function __construct(private readonly UsageContext $context) {}

    public function record(int $companyId, ?int $userId, int $sessionId, string $model, float $points): float
    {
        if ($companyId <= 0 || $points <= 0) {
            return 0.0;
        }
        try {
            $now = now();
            AiUsageLedger::query()->create([
                'company_id' => $companyId,
                'user_id' => $userId !== null && $userId > 0 ? $userId : null,
                'period' => QuotaService::period($now),
                'scene' => $this->context->hasCompany() ? $this->context->scene() : UsageContext::SCENE_GENERATE,
                'ref_type' => 'ai_session',
                'ref_id' => $sessionId,
                'model' => mb_substr($model, 0, 64),
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'cache_hit_tokens' => 0,
                'multiplier' => 1,
                'points' => $points,
                'created_at' => $now,
            ]);
            Cache::forget(QuotaService::usedCacheKey($companyId, QuotaService::period($now)));
            if ($this->context->hasCompany() && $this->context->companyId() === $companyId) {
                $this->context->addSpent($points);
            }

            return $points;
        } catch (Throwable $e) {
            Log::error('ai.context.charge_failed', ['session_id' => $sessionId, 'model' => $model, 'error' => $e->getMessage()]);

            return 0.0;
        }
    }
}
