<?php

namespace App\Support\Jdy2;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 Z-118）：rules-service 的套餐详情短缓存。
 *
 * 上游校验席位 / 系统数配额时，是在「已经对成员表加了行锁的事务里」同步去 rules-service 取套餐（5 秒超时、无缓存）：
 * 锁被一次 HTTP 拉长，两个并发的新增成员容易互相等到死锁，其中一个 500。
 * 20-identity.mjs 在 RulesPlanClient::fetchPlan 的入口和出口各加一行，用这里的缓存；
 * Jdy2OrgGuard 还会在进入成员写接口之前先把缓存热好，所以事务里基本不会再发 HTTP。
 * 只缓存成功取到的套餐；套餐在平台端改了之后最多晚一个缓存周期生效。
 */
final class PlanCache
{
    /**
     * @return array<string, mixed>|null
     */
    public static function get(int $planId): ?array
    {
        if ($planId <= 0 || self::ttl() <= 0) {
            return null;
        }

        try {
            $cached = Cache::get(self::key($planId));
        } catch (Throwable) {
            return null;
        }

        return is_array($cached) && (int) ($cached['id'] ?? 0) === $planId ? $cached : null;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    public static function put(int $planId, array $plan): void
    {
        if ($planId <= 0 || self::ttl() <= 0) {
            return;
        }

        try {
            Cache::put(self::key($planId), $plan, self::ttl());
        } catch (Throwable) {
            // 写不进缓存就是下次再取一遍，不影响结果
        }
    }

    private static function ttl(): int
    {
        return (int) config('jdy2.plan_cache_seconds', 60);
    }

    private static function key(int $planId): string
    {
        return 'jdy2:plan:'.$planId;
    }
}
