<?php

namespace App\Support\Jdy2;

use App\Domain\Auth\CompanyServiceClient;
use Illuminate\Support\Facades\Cache;

/**
 * jdy2 overlay 新增文件（审计修复 Z-067）：/auth/me 里向 company-service 取的两样东西加短缓存。
 *
 * 网关每个请求都调一次 users 的 /auth/me，上游 buildMePayload 每次再串行调 company 两次
 *（企业摘要 + 成员档案），company 只有 8 个进程，于是全站请求都在排这两个调用。
 * 这两样东西几十秒内几乎不变，缓存后同一个人 30 秒内只打 company 一次。
 * 由 overlay/patches.d/20-identity.mjs 把 AuthService::buildMePayload 里的两处调用换成这里的方法。
 *
 * 不缓存的情况：company 没答上来（上游此时回退成「名字为空、状态 active」）、成员档案查不到。
 * 这样 company 抖动时不会把一个错误结果钉住 30 秒。
 * 登录态本身不走这个缓存：token 是否还有效由 TokenPolicy 每次查库决定；企业被暂停时 company 会直接删 token。
 */
final class MeContextCache
{
    /**
     * @return array<int, array{name: string|null, status: string}>
     */
    public static function companyInfo(CompanyServiceClient $client, int $companyId): array
    {
        $ttl = (int) config('jdy2.me_context_cache_seconds', 30);
        if ($ttl <= 0 || $companyId <= 0) {
            return $client->infoByIds([$companyId]);
        }

        $key = self::companyKey($companyId);
        $cached = Cache::get($key);
        if (is_array($cached) && isset($cached['status'])) {
            return [$companyId => $cached];
        }

        $info = $client->infoByIds([$companyId]);
        $row = $info[$companyId] ?? null;
        // name 为空说明 company 没正常回答（或企业不存在），这种结果不缓存
        if (is_array($row) && is_string($row['name'] ?? null) && $row['name'] !== '') {
            Cache::put($key, $row, $ttl);
        }

        return $info;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function orgProfile(CompanyServiceClient $client, int $companyId, int $userId): ?array
    {
        $ttl = (int) config('jdy2.me_context_cache_seconds', 30);
        if ($ttl <= 0 || $companyId <= 0 || $userId <= 0) {
            return $client->orgPlatformUserProfile($companyId, $userId);
        }

        $key = self::profileKey($companyId, $userId);
        $cached = Cache::get($key);
        if (is_array($cached) && isset($cached['user_id'])) {
            return $cached;
        }

        $profile = $client->orgPlatformUserProfile($companyId, $userId);
        if (is_array($profile)) {
            Cache::put($key, $profile, $ttl);
        }

        return $profile;
    }

    /** 企业被暂停 / 恢复、成员级别或状态变了：马上丢掉缓存，不等它自己过期 */
    public static function forgetCompany(int $companyId): void
    {
        if ($companyId > 0) {
            Cache::forget(self::companyKey($companyId));
        }
    }

    public static function forgetProfile(int $companyId, int $userId): void
    {
        if ($companyId > 0 && $userId > 0) {
            Cache::forget(self::profileKey($companyId, $userId));
        }
    }

    private static function companyKey(int $companyId): string
    {
        return 'jdy2:me:company:'.$companyId;
    }

    private static function profileKey(int $companyId, int $userId): string
    {
        return 'jdy2:me:profile:'.$companyId.':'.$userId;
    }
}
