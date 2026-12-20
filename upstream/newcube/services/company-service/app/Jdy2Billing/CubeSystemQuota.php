<?php

namespace App\Jdy2Billing;

use App\Models\Tenant\SystemApp;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：系统数改读 billing 权益（契约 §3 max_cube_systems）。
 *
 * patches.d/50-billing-services.mjs 在 CompanyCubeSystemQuotaService::assertCanCreateSystemApp 开头插一行：
 * allows() 为 true 直接放行；抛 BillingDenied 原样回 billing 的 402；false 走上游原逻辑（rules 套餐）。
 * 计数口径同上游：租户库 system_apps 全表（租户连接已由调用方切好），加 lockForUpdate。
 */
final class CubeSystemQuota
{
    public static function allows(int $companyId): bool
    {
        $limit = BillingGate::effectiveLimit($companyId, 'max_cube_systems');
        if ($limit === null) {
            return false;
        }
        if ($limit < 0) {
            return true;
        }
        $current = (int) SystemApp::query()->lockForUpdate()->count();

        return BillingGate::stock($companyId, 'max_cube_systems', $current) === true;
    }
}
