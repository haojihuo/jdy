<?php

namespace App\Http\Middleware;

use App\Audit\AuditLogger;
use App\Support\Api;
use App\SupportView\SupportViewService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Y3 代查看接口的入口闸门（custops 侧；平台端另外先过 custops.admin，即 RequireGatewayToken）。用法 support.gate:<kind>：
 *   tenant    企业端授权页：网关口令 + 企业超管（X-Company-Role=super_admin，由网关按登录态盖）+ 非平台企业；X-Platform-Admin 必须不是 1
 *   internal  网关逐请求校验 / 退出：只要网关口令（没有用户身份）
 *   platform  平台端：在 custops.admin 之后，再要求开关打开
 * 开关 CUSTOMER_SUPPORT_VIEW_ENABLED=false → 一律 404（F7 默认关）。
 */
class SupportViewGate
{
    public function handle(Request $request, Closure $next, string $kind = 'platform'): Response
    {
        if (! SupportViewService::enabled()) {
            return Api::fail('SUPPORT_VIEW_DISABLED', '代查看功能未开启', 404);
        }
        if ($kind === 'platform') {
            return $next($request);
        }
        $expected = (string) config('custops.gateway_token', '');
        $given = (string) $request->headers->get('X-Custops-Gateway-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return Api::fail('CUSTOPS_FORBIDDEN', '只接受网关转发的请求', 403);
        }
        $request->attributes->set('cs_started_at', microtime(true));
        AuditLogger::requestId($request);
        if ($kind === 'internal') {
            return $next($request);
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return Api::fail('MISSING_AUTH_CONTEXT', '缺少企业和用户信息', 401);
        }
        if ((string) $request->headers->get('X-Platform-Admin', '') === '1'
            || in_array($companyId, (array) config('custops.platform_company_ids', [1]), true)) {
            return Api::fail('SUPPORT_PLATFORM_COMPANY', '平台企业不能授权代查看', 403);
        }
        if (strtolower(trim((string) $request->headers->get('X-Company-Role', ''))) !== 'super_admin') {
            return Api::fail('SUPER_ADMIN_ONLY', '只有企业超级管理员能管理平台协助授权', 403);
        }
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $request->attributes->set('role', 'super_admin');

        return $next($request);
    }
}
