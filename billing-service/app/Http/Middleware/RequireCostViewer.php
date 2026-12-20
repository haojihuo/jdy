<?php

namespace App\Http\Middleware;

use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 成本核算（/api/v1/billing/admin/cost/*）：在 billing.platform（平台企业的管理员）之上再收紧到「平台企业的超级管理员」。
 * 企业客户永远看不到成本：网关只给平台企业管理员带 X-Platform-Admin: 1，别的企业到不了这里。
 * 第三道：本服务自己再核一次企业是不是平台企业（BILLING_PLATFORM_COMPANY_IDS 或 company_settings.is_platform），
 * 不只信网关盖的 X-Platform-Admin 头。
 * COST_REQUIRE_SUPER_ADMIN=false 时放宽到平台企业的管理员。
 */
class RequireCostViewer
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->attributes->get('platform_admin')) {
            return Api::fail('PLATFORM_ADMIN_REQUIRED', '只有平台管理员能访问', 403);
        }
        $cid = (int) $request->attributes->get('company_id', 0);
        if (! self::isPlatformCompany($cid)) {
            Log::warning('cost.denied_not_platform_company', ['company_id' => $cid, 'user_id' => $request->attributes->get('user_id')]);

            return Api::fail('PLATFORM_ADMIN_REQUIRED', '只有平台管理员能访问', 403);
        }
        if ((bool) config('cost.require_super_admin', true) && $request->attributes->get('role') !== 'super_admin') {
            Log::warning('cost.denied_not_super_admin', ['company_id' => $request->attributes->get('company_id'), 'user_id' => $request->attributes->get('user_id')]);

            return Api::fail('COST_SUPER_ADMIN_REQUIRED', '成本核算只有平台超级管理员能看', 403);
        }

        return $next($request);
    }

    private static function isPlatformCompany(int $cid): bool
    {
        if ($cid <= 0) {
            return false;
        }
        if (in_array($cid, array_map('intval', (array) config('billing.platform_company_ids', [])), true)) {
            return true;
        }

        return DB::table('company_settings')->where('company_id', $cid)->where('is_platform', true)->exists();
    }
}
