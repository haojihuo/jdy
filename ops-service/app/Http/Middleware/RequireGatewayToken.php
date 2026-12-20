<?php

namespace App\Http\Middleware;

use App\Rbac\Directory;
use App\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 网关 → ops（/api/v1/ops/*）：只认 X-Ops-Gateway-Token（hash_equals；没配口令一律 403，fail-closed），然后信网关重写过的身份头：
 * X-User-Id、X-Company-Id（必须是平台企业）、X-Company-Role（super_admin / admin / member）、X-User-Name（rawurlencode 过）。
 * 员工、权限点由各控制器经 App\Http\Actor 判（/ops/me 对非员工也返回 200 + is_staff=false）。
 */
class RequireGatewayToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('ops.gateway_token', '');
        $given = (string) $request->headers->get('X-Ops-Gateway-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return Api::fail('OPS_GATEWAY_ONLY', '只接受网关转发的请求', 403);
        }
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return Api::fail('MISSING_AUTH_CONTEXT', '缺少企业和用户信息', 401);
        }
        if (! Directory::isPlatformCompany($companyId)) {
            return Api::fail('PLATFORM_ONLY', '只有平台企业的成员能访问', 403);
        }
        $role = strtolower(trim((string) $request->headers->get('X-Company-Role', 'member')));
        $request->attributes->set('user_id', $userId);
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('company_role', in_array($role, ['super_admin', 'admin'], true) ? $role : 'member');
        $request->attributes->set('user_name', Directory::cleanName(rawurldecode((string) $request->headers->get('X-User-Name', '')), $userId));

        return $next($request);
    }
}
