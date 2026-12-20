<?php

namespace App\Http\Middleware;

use App\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 平台端（/api/v1/partner/admin/**）：必须 X-Platform-Admin: 1（网关只给平台企业的管理员盖这个头）。要放在 gateway.token 之后 */
class RequirePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->attributes->get('platform_admin')) {
            return Api::fail('PLATFORM_ONLY', '只有平台管理员能访问', 403);
        }

        return $next($request);
    }
}
