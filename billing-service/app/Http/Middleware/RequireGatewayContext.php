<?php

namespace App\Http\Middleware;

use App\Billing\CompanyRegistry;
use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 企业端 / 平台端（/api/v1/billing/*）：网关口令 + 网关按登录状态盖上的 X-Company-Id / X-User-Id / X-Company-Role / X-Platform-Admin。
 * 浏览器传的同名头网关一律覆盖（§2），所以这里直接信。请求体、查询串里的企业号一概不看。
 *
 * 财务权限（D8）：超级管理员；或者超管在设置里指定的管理员（必须仍是管理员）。
 */
class RequireGatewayContext
{
    public function __construct(private readonly CompanyRegistry $companies) {}

    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('billing.gateway_token');
        $given = (string) $request->headers->get('X-Billing-Gateway-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return Api::fail('BILLING_FORBIDDEN', '只接受网关转发的请求', 403);
        }
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return Api::fail('MISSING_AUTH_CONTEXT', '缺少企业和用户信息', 401);
        }
        $role = strtolower(trim((string) $request->headers->get('X-Company-Role', 'member')));
        if (! in_array($role, ['super_admin', 'admin', 'member'], true)) {
            $role = 'member';
        }

        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $request->attributes->set('role', $role);
        $request->attributes->set('platform_admin', (string) $request->headers->get('X-Platform-Admin', '') === '1');

        $finance = $role === 'super_admin';
        if (! $finance && $role === 'admin') {
            $finance = in_array($userId, $this->companies->financeAdmins($this->companies->settings($companyId)), true);
        }
        $request->attributes->set('finance', $finance);

        return $next($request);
    }
}
