<?php

namespace App\SiteDomain\Http;

use App\Site\Support\SiteException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** CDN 设置里有密钥和计费来源：在 site.platform 之上再要求平台企业的超级管理员（角色由网关盖，不信浏览器） */
class SuperAdminOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->get('X-Company-Role') !== 'super_admin') {
            throw new SiteException(403, 'CDN_SUPER_ADMIN_ONLY', '只有平台超级管理员可以查看和修改 CDN 设置');
        }

        return $next($request);
    }
}
