<?php

namespace App\SiteDelegate\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 服务商端（/api/v1/site-delegate/*，网关 Jdy2SiteDelegateController 以服务商自己的企业身份转发）与网关解析口的闸门：
 * SITE_DELEGATE_ENABLED + 网关口令 + X-Company-Id / X-User-Id。服务商端的数据一律按 X-Company-Id（服务商企业）过滤，
 * 角色 X-Company-Role（super_admin / admin / member）决定能不能指派员工、结束授权。
 */
class PartnerGateway
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('site_delegate.enabled', true)) {
            return response()->json(['code' => 'SITE_DELEGATE_DISABLED', 'message' => '代建授权功能未开启', 'data' => null], 404, [], JSON_UNESCAPED_UNICODE);
        }
        $token = (string) config('site.gateway_token', '');
        $given = (string) $request->headers->get('X-Site-Gateway-Token', '');
        if ($token === '' || $given === '' || ! hash_equals($token, $given)) {
            return response()->json(['code' => 'SITE_GATEWAY_FORBIDDEN', 'message' => '只接受网关转发的请求', 'data' => null], 403, [], JSON_UNESCAPED_UNICODE);
        }
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '未登录或没有选择企业', 'data' => null], 401, [], JSON_UNESCAPED_UNICODE);
        }
        $role = strtolower((string) $request->headers->get('X-Company-Role', ''));
        $request->attributes->set('sd_company_id', $companyId);
        $request->attributes->set('sd_user_id', $userId);
        $request->attributes->set('sd_role', in_array($role, ['super_admin', 'admin', 'member'], true) ? $role : 'member');

        return $next($request);
    }
}
