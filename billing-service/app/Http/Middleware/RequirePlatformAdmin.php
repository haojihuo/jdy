<?php

namespace App\Http\Middleware;

use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 平台端（/api/v1/billing/admin/*）：必须 X-Platform-Admin: 1（网关只给平台企业的管理员盖这个头，§2） */
class RequirePlatformAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->attributes->get('platform_admin')) {
            return Api::fail('PLATFORM_ADMIN_REQUIRED', '只有平台管理员能访问', 403);
        }

        return $next($request);
    }
}
