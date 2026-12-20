<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台后台接口（/pages/admin/*，平台后台 X5）：只给平台企业的超管 / 管理员（契约 22 D3 / 23 E3）。
 * 网关 Jdy2PlatformRouteGuard 对 pages/admin* 已按 need=platform_admin 拦了一道；这里是服务自己的底线：
 * 企业号要在 page.platform_company_ids 里，并且操作人等级是 super_admin / admin（ResolveActor 问 company-service，问不到按 employee）。
 * 排在 gateway.context、actor 之后。
 */
class RequirePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->attributes->get('company_id', 0);
        if (! in_array($companyId, (array) config('page.platform_company_ids', [1]), true) || ! $request->attributes->get('is_admin')) {
            return response()->json(['code' => 'PAGE_PLATFORM_ONLY', 'message' => '该功能仅平台管理员可用'], 403);
        }

        return $next($request);
    }
}
