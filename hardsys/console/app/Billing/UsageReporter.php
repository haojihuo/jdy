<?php

namespace App\Billing;

use App\Models\HsModelCall;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 把一次模型调用记进 ai-service 的企业 AI 额度账本（`POST /api/v1/ai/internal/usage`，X-Ai-Internal-Token）。
 *
 *  - 写死系统与 AI 生成系统 / 问数共用一本账、一套点数规则（1 点 ≈ 1,000 token，思考模型加权），套餐中心按场景能看到。
 *  - 记账绝不能把主流程打断：请求失败只记日志，hs_model_calls.points 留空，可事后用 hs:usage-backfill 补报。
 *  - 没有 company_id 的调用（评测、冒烟、命令行）不记账。
 */
final class UsageReporter
{
    /** @param array<string, mixed> $cfg config('hardsys.billing') */
    public function __construct(private readonly array $cfg) {}

    public function enabled(): bool
    {
        return (bool) ($this->cfg['enabled'] ?? false) && (string) ($this->cfg['internal_token'] ?? '') !== '' && (string) ($this->cfg['ai_service_url'] ?? '') !== '';
    }

    /** 回报一行调用记录；成功时把 points / billed_at 写回这行。返回点数（没记账为 null）。 */
    public function report(HsModelCall $call): ?float
    {
        if (! $this->enabled() || (int) $call->company_id <= 0 || $call->status !== 'ok') {
            return null;
        }
        // completion_tokens 已含思考 token（reasoning_tokens 是其子集），不另加
        if ((int) $call->prompt_tokens + (int) $call->completion_tokens <= 0) {
            return null;
        }
        try {
            $r = Http::withHeaders(['X-Ai-Internal-Token' => (string) $this->cfg['internal_token'], 'Accept' => 'application/json'])
                ->timeout((int) ($this->cfg['timeout'] ?? 5))->connectTimeout(3)
                ->post(rtrim((string) $this->cfg['ai_service_url'], '/').'/api/v1/ai/internal/usage', [
                    'company_id' => (int) $call->company_id,
                    'user_id' => (int) ($call->user_id ?? 0),
                    'scene' => Scenes::fromStage((string) $call->stage),
                    'ref_type' => 'hs_system',
                    'ref_id' => (int) ($call->system_id ?? 0),
                    'model' => (string) $call->model,
                    'prompt_tokens' => (int) $call->prompt_tokens,
                    'completion_tokens' => (int) $call->completion_tokens,
                    'cache_hit_tokens' => (int) $call->cached_tokens,
                    // 补报历史调用时记到发生当月
                    'at' => $call->created_at?->toIso8601String(),
                ]);
            if (! $r->successful()) {
                Log::warning('hs.usage.report_failed', ['call_id' => $call->id, 'status' => $r->status(), 'body' => mb_substr($r->body(), 0, 300)]);

                return null;
            }
            $points = (float) ($r->json('data.points') ?? 0);
            $call->forceFill(['points' => $points, 'billed_at' => now()])->save();

            return $points;
        } catch (Throwable $e) {
            Log::warning('hs.usage.report_failed', ['call_id' => $call->id, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
