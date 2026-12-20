<?php

namespace App\Http\Middleware;

use App\Audit\AuditLogger;
use App\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 网关 → custops（C0 §4.1）：只认 X-Custops-Gateway-Token（hash_equals；本服务没配口令时一律 403，fail-closed），
 * 然后信网关盖的身份头；客户中心只有平台端，所以同时要求 X-Platform-Admin: 1（网关只给平台企业的超管 / 管理员盖）。
 * 企业号、用户号放进 request()->attributes：company_id、user_id、role。
 */
class RequireGatewayToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set('cs_started_at', microtime(true));
        $expected = (string) config('custops.gateway_token', '');
        $given = (string) $request->headers->get('X-Custops-Gateway-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return Api::fail('CUSTOPS_FORBIDDEN', '只接受网关转发的请求', 403);
        }
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return Api::fail('MISSING_AUTH_CONTEXT', '缺少企业和用户信息', 401);
        }
        if ((string) $request->headers->get('X-Platform-Admin', '') !== '1') {
            return Api::fail('PLATFORM_ONLY', '只有平台管理员能访问', 403);
        }
        $role = strtolower(trim((string) $request->headers->get('X-Company-Role', 'member')));
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $request->attributes->set('role', in_array($role, ['super_admin', 'admin'], true) ? $role : 'member');
        AuditLogger::requestId($request);

        return $next($request);
    }
}
