<?php

namespace App\Http\Middleware;

use App\Billing\Invoice\InvoiceSettings;
use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台端开票（/api/v1/billing/admin/invoice/*）的权限（H5「finInvoice」平台侧）：
 *   1. 网关盖的 X-Platform-Admin: 1（只给平台企业的管理员）；
 *   2. 本服务自己再核一次是平台企业（BILLING_PLATFORM_COMPANY_IDS 或 company_settings.is_platform），不只信网关的头；
 *   3. 平台超级管理员，或者开票配置里「开票审核人」名单里的人（平台财务）。普通平台管理员看不到。
 * 参数 config = 只有平台超级管理员（改开票配置）。
 */
class RequireInvoicePlatform
{
    public function handle(Request $request, Closure $next, string $level = 'review'): Response
    {
        $cid = (int) $request->attributes->get('company_id', 0);
        $uid = (int) $request->attributes->get('user_id', 0);
        if (! $request->attributes->get('platform_admin') || ! self::isPlatformCompany($cid)) {
            return Api::fail('PLATFORM_ADMIN_REQUIRED', '只有平台管理员能访问', 403);
        }
        $super = $request->attributes->get('role') === 'super_admin';
        if ($level === 'config') {
            if (! $super) {
                return Api::fail('INVOICE_SUPER_ADMIN_REQUIRED', '开票配置只有平台超级管理员能改', 403);
            }
        } elseif (! $super && ! in_array($uid, array_map('intval', (array) app(InvoiceSettings::class)->get()['reviewer_user_ids']), true)) {
            Log::info('invoice.platform_denied', ['company_id' => $cid, 'user_id' => $uid]);

            return Api::fail('INVOICE_REVIEWER_REQUIRED', '只有平台超级管理员和开票审核人能处理开票', 403);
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
