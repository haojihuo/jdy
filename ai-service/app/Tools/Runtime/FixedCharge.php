<?php

namespace App\Tools\Runtime;

use App\Billing\QuotaService;
use App\Billing\UsageContext;
use App\Models\AiToolRun;
use App\Models\AiUsageLedger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 按次计费的能力（不产生 token 的专用接口）：调用成功后按固定点数记一行账，挂在这次运行上。
 * 记账失败只写日志，不让已经拿到的结果作废。
 */
class FixedCharge
{
    public function record(RunContext $ctx, AiToolRun $run, string $model, float $points): void
    {
        if ($ctx->companyId <= 0 || $points <= 0) {
            return;
        }
        try {
            $now = now();
            AiUsageLedger::query()->create([
                'company_id' => $ctx->companyId,
                'user_id' => $ctx->userId > 0 ? $ctx->userId : null,
                'period' => QuotaService::period($now),
                'scene' => UsageContext::SCENE_TOOL,
                'ref_type' => 'tool_run',
                'ref_id' => $run->id,
                'model' => mb_substr($model, 0, 64),
                'prompt_tokens' => 0,
                'completion_tokens' => 0,
                'total_tokens' => 0,
                'cache_hit_tokens' => 0,
                'multiplier' => 1,
                'points' => $points,
                'created_at' => $now,
            ]);
            Cache::forget(QuotaService::usedCacheKey($ctx->companyId, QuotaService::period($now)));
        } catch (Throwable $e) {
            Log::error('ai_tool.fixed_charge_failed', ['run_id' => $run->id, 'model' => $model, 'error' => ErrorText::log($e)]);
        }
    }
}
