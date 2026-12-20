<?php

namespace App\Http\Middleware;

use App\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 契约 §2「网关 → market」：只认 X-Market-Gateway-Token，然后信网关盖上的身份头（浏览器传的同名头网关一律覆盖）。
 * 请求体、查询串里的企业号、用户号一概不看。
 *
 * 放进 request()->attributes：company_id、user_id、role（super_admin/admin/member）、platform_admin（bool）、
 * delegate_id、real_user_id（委托会话才有；市场接口一律拒绝委托会话，见 MarketContext）。
 */
class RequireGatewayToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('market.gateway_token');
        $given = (string) $request->headers->get('X-Market-Gateway-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return Api::fail('MARKET_FORBIDDEN', '只接受网关转发的请求', 403);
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
        $delegateId = (int) $request->headers->get('X-Delegate-Id', 0);
        $request->attributes->set('delegate_id', $delegateId > 0 ? $delegateId : null);
        $realUser = (int) $request->headers->get('X-Real-User-Id', 0);
        $request->attributes->set('real_user_id', $realUser > 0 ? $realUser : null);

        return $next($request);
    }
}
