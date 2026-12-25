<?php

namespace App\Billing;

use App\Billing\Upstream\UpstreamClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 企业的计费身份和设置。
 *
 * 平台企业（D4，不计费，所有检查放行）的认定：
 *   1. .env 的 BILLING_PLATFORM_COMPANY_IDS（和 company-service 的 PLATFORM_COMPANY_ID 同值）；
 *   2. company_settings.is_platform（平台端可标）；
 *   3. 问 company-service 的 GET /api/v1/companies/me/subscription（上游用 PlatformCompany::matches 回 is_platform），
 *      结果缓存，问到 true 就落到 company_settings。问不到不算平台企业（按普通企业计费，只会更严）。
 * 身份桥企业（D5，一期不计费）：BILLING_BRIDGE_COMPANY_IDS 或 company_settings.is_bridge。
 */
class CompanyRegistry
{
    public const DEFAULT_THRESHOLDS = [80, 100];

    public function __construct(private readonly UpstreamClient $upstream) {}

    /** 取设置行，没有就建一行（并发时靠 company_id 唯一索引兜底） */
    public function settings(int $companyId): object
    {
        $row = DB::table('company_settings')->where('company_id', $companyId)->first();
        if ($row === null) {
            DB::table('company_settings')->insertOrIgnore([
                'company_id' => $companyId,
                'overage_mode' => 'STOP',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $row = DB::table('company_settings')->where('company_id', $companyId)->first();
        }

        return $row;
    }

    /** 锁住这家企业的设置行（并发槽、试用这类「先数再写」的操作用它串行化） */
    public function lock(int $companyId): object
    {
        $row = DB::table('company_settings')->where('company_id', $companyId)->lockForUpdate()->first();
        if ($row !== null) {
            return $row;
        }
        $this->settings($companyId);

        return DB::table('company_settings')->where('company_id', $companyId)->lockForUpdate()->first();
    }

    public function isPlatform(int $companyId): bool
    {
        if (in_array($companyId, (array) config('billing.platform_company_ids'), true)) {
            return true;
        }
        $row = DB::table('company_settings')->where('company_id', $companyId)->first();
        if ($row !== null && $row->is_platform) {
            return true;
        }
        if (! config('billing.platform_probe')) {
            return false;
        }

        $snap = $this->upstreamSnapshot($companyId);
        if ($snap === null) {
            // 问不到：按「不是平台企业」处理（只会更严）；失败结果负缓存 30 秒，见 upstreamSnapshot
            return false;
        }
        $probe = (bool) ($snap['is_platform'] ?? false);
        if ($probe) {
            $this->settings($companyId);
            DB::table('company_settings')->where('company_id', $companyId)->update(['is_platform' => true, 'updated_at' => now()]);
        }

        return $probe;
    }

    /**
     * company-service 的订阅快照（GET /api/v1/companies/me/subscription：plan_id、plan_code、is_platform …）。
     * 成功缓存 platform_probe_ttl；失败缓存 platform_probe_fail_ttl（默认 30 秒）并返回 null ——
     * 复核 P2-6：company-service 不通时原来每次都同步探测（超时 10 秒），各服务调 billing 会整体超时。
     *
     * @return array<string, mixed>|null
     */
    public function upstreamSnapshot(int $companyId): ?array
    {
        $key = 'billing:upstream-snap:'.$companyId;
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached['ok'] ? $cached['data'] : null;
        }
        try {
            $data = $this->upstream->subscriptionSnapshot($companyId);
            Cache::put($key, ['ok' => true, 'data' => $data], (int) config('billing.platform_probe_ttl'));

            return $data;
        } catch (Throwable) {
            Cache::put($key, ['ok' => false], max(1, (int) config('billing.platform_probe_fail_ttl', 30)));

            return null;
        }
    }

    /**
     * 企业在 company-service 里还在不在：true 在；false 确实不存在；null 现在问不到（调用方稍后再问，不能当成不存在）。
     * 「不存在」和「问不到」只记 platform_probe_fail_ttl（默认 30 秒），企业刚建好时不会被旧结果挡住。
     */
    public function existsUpstream(int $companyId): ?bool
    {
        $key = 'billing:upstream-exists:'.$companyId;
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached === 'gone' ? false : null;
        }
        $ttl = max(1, (int) config('billing.platform_probe_fail_ttl', 30));
        try {
            $missing = $this->upstream->companyMissing($companyId);
        } catch (Throwable) {
            Cache::put($key, 'unknown', $ttl);

            return null;
        }
        if ($missing) {
            Cache::put($key, 'gone', $ttl);
        }

        return ! $missing;
    }

    /** 上游快照里的套餐是不是「无限」（存量迁移用的 UNLIMITED(100)，见 billing:migrate-existing） */
    public static function isUnlimitedUpstreamPlan(?array $snap): bool
    {
        if ($snap === null) {
            return false;
        }
        $id = (int) ($snap['plan_id'] ?? 0);
        $code = strtoupper((string) ($snap['plan_code'] ?? ''));
        $internalPlanId = (int) (DB::table('editions')->where('code', 'INTERNAL')->value('upstream_plan_id') ?? 0);

        return ($id > 0 && ($id === (int) config('billing.legacy_unlimited_plan_id') || $id === $internalPlanId))
            || ($code !== '' && $code === strtoupper((string) config('billing.upstream_internal_plan_code', 'UNLIMITED')));
    }

    public function isBridge(int $companyId): bool
    {
        if (in_array($companyId, (array) config('billing.bridge_company_ids'), true)) {
            return true;
        }
        $row = DB::table('company_settings')->where('company_id', $companyId)->first();

        return $row !== null && (bool) $row->is_bridge;
    }

    /** @return list<int> */
    public function thresholds(object $settings): array
    {
        $v = $settings->alert_thresholds ? json_decode((string) $settings->alert_thresholds, true) : null;
        if (! is_array($v) || $v === []) {
            return self::DEFAULT_THRESHOLDS;
        }

        return array_values(array_map('intval', $v));
    }

    /** @return list<int> */
    public function financeAdmins(object $settings): array
    {
        $v = $settings->finance_admin_ids ? json_decode((string) $settings->finance_admin_ids, true) : null;

        return is_array($v) ? array_values(array_map('intval', $v)) : [];
    }

    public function lowBalanceCents(object $settings): int
    {
        return $settings->low_balance_cents !== null ? (int) $settings->low_balance_cents : (int) config('billing.low_balance_default_cents');
    }
}
