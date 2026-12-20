<?php

namespace App\SitePartnerKit\Http\Middleware;

use App\SitePartnerKit\Support\KitJson;
use App\SitePartnerKit\Support\PartnerDirectory;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 工作台 /api/v1/website/kit/*：跟在 S1 的 site.tenant（网关口令 + 企业管理员）后面，
 * 再确认「当前企业是正常状态的服务商」，把 partner_id 放进 attributes（kit_partner_id）。
 * 伙伴身份只由网关可信头推导（X-Company-Id），从不接受前端传 partner_id。
 */
class RequireKitPartner
{
    public function __construct(private readonly PartnerDirectory $partners) {}

    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0) {
            return KitJson::fail('SITE_KIT_FORBIDDEN', '没有企业身份', 403);
        }
        $p = $this->partners->resolve($companyId, $userId);
        if ($p === null) {
            return KitJson::fail('SITE_KIT_NOT_PARTNER', '当前企业不是正常状态的服务商，不能使用官网素材工具', 403);
        }
        $request->attributes->set('kit_partner_id', $p['partner_id']);
        $request->attributes->set('kit_partner_name', $p['name']);

        return $next($request);
    }
}
