<?php

namespace App\Billing;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 企业当前套餐的 AI 额度（点 / 月）。
 *
 * 走 company-service 既有内部接口 GET /api/v1/internal/plan-quota-limits?keys=ai_traffic_quota
 *   → { plan_id, limits: { ai_traffic_quota: N }, unlimited }
 * 平台企业 unlimited=true；套餐里没配这个键时 company-service 按 0 返回（= 该套餐不含 AI）。
 * 查不到（服务不可达 / 5xx）返回 null，调用方放行并记日志。
 */
final class PlanLimitClient
{
    public const QUOTA_KEY = 'ai_traffic_quota';

    private const LAST_KNOWN_TTL = 7 * 86400;

    /**
     * @return array{plan_id: ?int, limit: int, unlimited: bool}|null
     */
    public function limit(int $companyId): ?array
    {
        if ($companyId <= 0) {
            return null;
        }
        $ttl = max(5, (int) config('deepseek.quota.limit_cache_ttl', 300));

        $cached = Cache::get(self::cacheKey($companyId));
        if (is_array($cached)) {
            return $cached;
        }

        $resolved = $this->fetch($companyId);
        if ($resolved !== null) {
            Cache::put(self::cacheKey($companyId), $resolved, $ttl);
            // 另存一份长期的「上次查到的结果」：套餐接口临时查不到时沿用它，而不是直接按不限量放行（复核 R2-16）
            Cache::put(self::lastKnownKey($companyId), $resolved, self::LAST_KNOWN_TTL);

            return $resolved;
        }

        /*
         * 查不到（服务不可达 / 5xx / 对端打开了口令强制而口令对不上）：
         * 以前一律返回 null → 调用方按不限量放行，全平台的 AI 额度会在没人察觉的情况下失效。
         * 现在先用上次成功查到的结果顶着（最多 7 天），并把这次失败记成 error 方便告警；
         * 从来没查到过的企业仍返回 null（放行），不能因为查不到就把 AI 全停。
         */
        $last = Cache::get(self::lastKnownKey($companyId));
        if (is_array($last)) {
            Log::error('ai.quota.limit_lookup_stale', ['company_id' => $companyId]);
            // 短缓存一下，别每个请求都去打一次已经不通的接口
            Cache::put(self::cacheKey($companyId), $last, 30);

            return $last;
        }

        return null;
    }

    public static function forget(int $companyId): void
    {
        Cache::forget(self::cacheKey($companyId));
    }

    public static function lastKnownKey(int $companyId): string
    {
        return 'ai_quota:limit_last:'.$companyId;
    }

    public static function cacheKey(int $companyId): string
    {
        return 'ai_quota:limit:'.$companyId;
    }

    /** @return array{plan_id: ?int, limit: int, unlimited: bool}|null */
    private function fetch(int $companyId): ?array
    {
        $base = rtrim((string) config('atomic.company_url'), '/');
        if ($base === '') {
            return null;
        }

        try {
            $response = Http::timeout(6)
                ->acceptJson()
                ->withHeaders(['X-Company-Id' => (string) $companyId] + \App\Support\ServiceAuth::token())
                ->get($base.'/api/v1/internal/plan-quota-limits', ['keys' => self::QUOTA_KEY]);
            $body = $response->json();
            if (! $response->successful() || ! is_array($body) || ! array_key_exists('limits', $body)) {
                Log::warning('ai.quota.limit_lookup_failed', ['company_id' => $companyId, 'status' => $response->status()]);

                return null;
            }

            $unlimited = ! empty($body['unlimited']);
            $raw = is_array($body['limits']) ? ($body['limits'][self::QUOTA_KEY] ?? 0) : 0;
            $limit = is_numeric($raw) ? (int) min((float) $raw, PHP_INT_MAX) : 0;

            return [
                'plan_id' => isset($body['plan_id']) && is_numeric($body['plan_id']) ? (int) $body['plan_id'] : null,
                'limit' => max(0, $limit),
                // 套餐中心约定 ≥ 10 亿当作「不限」
                'unlimited' => $unlimited || $limit >= 1_000_000_000,
            ];
        } catch (Throwable $e) {
            Log::warning('ai.quota.limit_lookup_exception', ['company_id' => $companyId, 'error' => $e->getMessage()]);

            return null;
        }
    }
}
