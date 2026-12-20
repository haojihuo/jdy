<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 企业端 / 平台端接口只接受网关转发的请求：X-Site-Gateway-Token 对（网关从自己的 .env 取，浏览器同名头网关不转），
 * 并且带网关按登录状态盖上的 X-Company-Id / X-User-Id。企业号只从这里来，请求体、查询串里的企业号一概不看。
 */
class RequireSiteGateway
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('site.gateway_token', '');
        $given = (string) $request->headers->get('X-Site-Gateway-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'SITE_FORBIDDEN', 'message' => '只接受网关转发的请求', 'data' => null], 403, [], JSON_UNESCAPED_UNICODE);
        }
        $cid = (string) $request->headers->get('X-Company-Id', '');
        $uid = (string) $request->headers->get('X-User-Id', '');
        if (preg_match('/^[1-9][0-9]{0,17}$/', $cid) !== 1 || preg_match('/^[1-9][0-9]{0,17}$/', $uid) !== 1) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少企业和用户信息', 'data' => null], 401, [], JSON_UNESCAPED_UNICODE);
        }
        $request->attributes->set('company_id', (int) $cid);
        $request->attributes->set('user_id', (int) $uid);

        return $next($request);
    }
}
