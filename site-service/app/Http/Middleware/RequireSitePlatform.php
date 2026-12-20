<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台端（/website-admin/*）：网关守卫 website_admin 规则（平台企业超管 / 管理员 + ops.perm）先拦一道；
 * 这里再核：X-Platform-Admin: 1（网关只在平台管理员时盖）且企业号是平台企业。
 */
class RequireSitePlatform
{
    public function handle(Request $request, Closure $next): Response
    {
        $cid = (int) $request->attributes->get('company_id', 0);
        if ($request->headers->get('X-Platform-Admin') !== '1' || ! in_array($cid, (array) config('site.platform_company_ids', [1]), true)) {
            return response()->json(['code' => 'PLATFORM_ONLY', 'message' => '该功能仅平台管理员可用', 'data' => null], 403, [], JSON_UNESCAPED_UNICODE);
        }
        $request->attributes->set('site_actor_type', 'platform');

        return $next($request);
    }
}
