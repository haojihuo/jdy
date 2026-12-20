<?php

namespace App\Services\BridgePlan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 网关 → 身份桥（jdy2/bridge-service，127.0.0.1:9216）：某企业是否已绑定普惠智巡机构、套餐快照（契约 v1.2 §4.5 TENANT_PLAN）、是否锁定。
 * overlay 新增文件；套餐中心与只读守卫共用。结果缓存 60 秒（桥不可达时缓存 20 秒的「未知」）。
 *
 * 桥不可达时的处理（审计 Z-097）：原来一律 fail-open，桥一挂所有套餐锁同时失效。现在分两种：
 *   - 从没确认过绑定关系的企业：仍然返回 null（不知道 → 不锁），绝大多数企业和普惠智巡无关，不能被桥的故障连累；
 *   - 之前确认过「已绑定」的企业（记在缓存里，30 天）：连续查不到超过宽限时间（默认 30 分钟，留给桥重启 / 发版）后按锁定处理，
 *     lock_reason=BRIDGE_UNREACHABLE。桥恢复、查到真实状态后立即按真实状态走。
 *   BRIDGE_PLAN_LOCK_FAIL_CLOSED=false 可以整体退回原来的行为；BRIDGE_PLAN_LOCK_FAIL_GRACE_MINUTES 调宽限时间。
 *
 * .env：ATOMIC_BRIDGE_URL=http://127.0.0.1:9216   BRIDGE_INTERNAL_TOKEN=<与 bridge-service 同一把内部口令>
 */
final class BridgePlanClient
{
    private const TTL_OK = 60;

    private const TTL_FAIL = 20;

    /** 「确认过已绑定」的记忆保留多久：每次查到 bound=true 都会续期，查到 bound=false 立即清掉 */
    private const TTL_KNOWN_BOUND = 30 * 86400;

    public static function configured(): bool
    {
        return trim((string) config('atomic.bridge_url', '')) !== '' && trim((string) config('atomic.bridge_internal_token', '')) !== '';
    }

    public static function cacheKey(int $companyId): string
    {
        return 'bridge_tenant_plan:'.$companyId;
    }

    public static function forget(int $companyId): void
    {
        if ($companyId > 0) {
            Cache::forget(self::cacheKey($companyId));
        }
    }

    private static function knownBoundKey(int $companyId): string
    {
        return 'bridge_tenant_known_bound:'.$companyId;
    }

    private static function failSinceKey(int $companyId): string
    {
        return 'bridge_tenant_fail_since:'.$companyId;
    }

    /**
     * 桥查不到时的兜底：已知绑定的企业在宽限期之后按锁定返回，其余返回 null。
     *
     * @return array<string, mixed>|null
     */
    private static function unreachableFallback(int $companyId): ?array
    {
        if (! (bool) config('jdy2_guard.bridge_lock_fail_closed', true)) {
            return null;
        }
        $known = Cache::get(self::knownBoundKey($companyId));
        if (! is_array($known)) {
            return null;
        }
        $now = time();
        $since = Cache::get(self::failSinceKey($companyId));
        if (! is_numeric($since)) {
            $since = $now;
            Cache::put(self::failSinceKey($companyId), $since, 86400);
        }
        $grace = 60 * max(0, (int) config('jdy2_guard.bridge_lock_fail_grace_minutes', 30));
        if ($now - (int) $since < $grace) {
            return null;
        }

        return [
            'bound' => true,
            'locked' => true,
            'managed_by' => (string) ($known['managed_by'] ?? '普惠智巡'),
            'tenant' => null,
            'plan' => null,
            'lock_reason' => 'BRIDGE_UNREACHABLE',
            'lock_message' => '暂时无法确认机构套餐状态',
        ];
    }

    /**
     * @return array{bound: bool, locked: bool, managed_by?: string, tenant?: array<string, mixed>|null, plan?: array<string, mixed>|null, lock_reason?: ?string, lock_message?: ?string}|null
     *         null = 桥未配置，或不可达且该企业没有确认过绑定关系（调用方按「不知道」处理，不锁、不改页面）
     */
    public static function lookup(int $companyId): ?array
    {
        if ($companyId <= 0 || ! self::configured()) {
            return null;
        }
        $key = self::cacheKey($companyId);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return ($cached['_unknown'] ?? false) ? null : $cached;
        }

        $base = rtrim((string) config('atomic.bridge_url'), '/');
        try {
            $r = Http::timeout(4)->acceptJson()
                ->withHeaders(['X-Internal-Token' => (string) config('atomic.bridge_internal_token')])
                ->get($base.'/internal/tenant-plan', ['company_id' => $companyId]);
            $body = $r->json();
            if ($r->successful() && is_array($body) && ($body['ok'] ?? false) === true) {
                $out = [
                    'bound' => (bool) ($body['bound'] ?? false),
                    'locked' => (bool) ($body['locked'] ?? false),
                    'managed_by' => (string) ($body['managed_by'] ?? '普惠智巡'),
                    'tenant' => is_array($body['tenant'] ?? null) ? $body['tenant'] : null,
                    'plan' => is_array($body['plan'] ?? null) ? $body['plan'] : null,
                    'lock_reason' => isset($body['lock_reason']) ? (string) $body['lock_reason'] : null,
                    'lock_message' => isset($body['lock_message']) ? (string) $body['lock_message'] : null,
                ];
                Cache::put($key, $out, self::TTL_OK);
                // 记住绑定关系，供桥不可达时兜底；查到了真实状态，失败计时清零
                if ($out['bound']) {
                    Cache::put(self::knownBoundKey($companyId), ['managed_by' => $out['managed_by'], 'at' => time()], self::TTL_KNOWN_BOUND);
                } else {
                    Cache::forget(self::knownBoundKey($companyId));
                }
                Cache::forget(self::failSinceKey($companyId));

                return $out;
            }
            Log::warning('bridge_plan.lookup_failed', ['company_id' => $companyId, 'status' => $r->status()]);
        } catch (Throwable $e) {
            Log::warning('bridge_plan.lookup_exception', ['company_id' => $companyId, 'error' => $e->getMessage()]);
        }
        try {
            $fallback = self::unreachableFallback($companyId);
        } catch (Throwable) {
            $fallback = null;
        }
        if ($fallback !== null) {
            Log::warning('bridge_plan.unreachable_locked_known_bound', ['company_id' => $companyId]);
            Cache::put($key, $fallback, self::TTL_FAIL);

            return $fallback;
        }
        Cache::put($key, ['_unknown' => true], self::TTL_FAIL);

        return null;
    }
}
