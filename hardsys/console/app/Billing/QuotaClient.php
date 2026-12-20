<?php

namespace App\Billing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 企业 AI 额度判定（问 ai-service `GET /api/v1/ai/internal/usage`，额度规则全在那边，这里只消费结论）。
 *
 *  - 套餐额度 0 → 403 AI_NOT_IN_PLAN；用完 / 起步余额不够 → 409 AI_QUOTA_EXCEEDED（错误体与 ai-service 同形，前端同一套「去套餐中心」弹窗）
 *  - 平台企业 / 不限套餐 / 查不到套餐 / ai-service 不可达 → 放行（fail-open，和 ai-service 一样不能因为查不到就把 AI 全停）
 *  - HS_QUOTA_ENFORCE=false 时只查不拦（公测前期「只计量不拦截」用）
 */
final class QuotaClient
{
    private const TTL = 20;

    /** @param array<string, mixed> $cfg config('hardsys.billing') */
    public function __construct(private readonly array $cfg) {}

    public function enabled(): bool
    {
        return (string) ($this->cfg['internal_token'] ?? '') !== '' && (string) ($this->cfg['ai_service_url'] ?? '') !== '';
    }

    public function enforced(): bool
    {
        return $this->enabled() && (bool) ($this->cfg['enforce'] ?? true);
    }

    /** @return array<string, mixed>|null ai-service 的额度摘要；拿不到为 null */
    public function summary(int $companyId, bool $fresh = false): ?array
    {
        if (! $this->enabled() || $companyId <= 0) {
            return null;
        }
        $key = "hs_quota:{$companyId}";
        if ($fresh) {
            Cache::forget($key);
        }

        return Cache::remember($key, self::TTL, function () use ($companyId): ?array {
            try {
                $r = Http::withHeaders(['X-Ai-Internal-Token' => (string) $this->cfg['internal_token'], 'X-Company-Id' => (string) $companyId, 'Accept' => 'application/json'])
                    ->timeout((int) ($this->cfg['timeout'] ?? 5))->connectTimeout(3)
                    ->get(rtrim((string) $this->cfg['ai_service_url'], '/').'/api/v1/ai/internal/usage', ['scenes' => 1]);
                if (! $r->successful() || ! is_array($r->json('data'))) {
                    Log::warning('hs.quota.lookup_failed', ['company_id' => $companyId, 'status' => $r->status()]);

                    return null;
                }

                return $r->json('data');
            } catch (Throwable $e) {
                Log::warning('hs.quota.lookup_failed', ['company_id' => $companyId, 'error' => $e->getMessage()]);

                return null;
            }
        });
    }

    /**
     * 动作开始前判额。$action = min_points 配置键（pm / proto / pipeline），起步余额不够也拒。
     *
     * @throws QuotaDenied
     */
    public function assertAvailable(int $companyId, string $action): ?array
    {
        $summary = $this->summary($companyId);
        if ($summary === null || ! $this->enforced() || empty($summary['enforced'])) {
            return $summary;
        }
        $limit = (int) ($summary['limit'] ?? 0);
        if ($limit <= 0) {
            throw QuotaDenied::notInPlan($summary);
        }
        $need = max(0.0, (float) (($this->cfg['min_points'] ?? [])[$action] ?? 0));
        $remaining = (float) ($summary['remaining'] ?? 0);
        if ($remaining <= 0 || ($need > 0 && $remaining < $need)) {
            throw QuotaDenied::exceeded($summary, $need, Scenes::LABELS[match ($action) {
                'pm' => Scenes::PM, 'proto' => Scenes::PROTO, 'pipeline' => Scenes::PIPELINE, default => Scenes::OTHER,
            }]);
        }

        return $summary;
    }

    /**
     * 模型出口处的兜底判额（审计 Z-050）：路由层 QuotaGate 的清单漏掉某个入口时，至少在真正调模型前再拦一次。
     *   - HTTP 请求里同步调模型（上传图片转文字、手改计划书回填…）：一律判「还有没有余额」；
     *   - 队列任务（研究 / 原型 / 流水线，runningInConsole）：默认不判——进行中的任务不半途而废；HS_QUOTA_ENFORCE_IN_JOBS=true 时也判。
     * 没有 company_id 的调用（评测、冒烟、命令行）不判，和记账口径一致。
     *
     * @throws QuotaDenied
     */
    public function guardCall(int $companyId): void
    {
        if ($companyId <= 0 || ! $this->enforced()) {
            return;
        }
        if (app()->runningInConsole() && ! (bool) ($this->cfg['enforce_in_jobs'] ?? false)) {
            return;
        }
        $this->assertAvailable($companyId, '');
    }
}
