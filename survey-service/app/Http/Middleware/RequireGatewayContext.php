<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 管理接口只接受网关透传的租户上下文（X-Company-Id / X-User-Id）。
 * 本服务只监听 127.0.0.1，浏览器到不了这里；这两个头由网关 bridge 根据登录态盖上。
 *
 * 审计 Z-090：「只监听本机」挡不住本机上别的进程（任何一个被攻破的 fpm 池、能带头的 SSRF）伪造这两个头冒充任意企业的任意用户。
 * 所以再验一把网关带来的内部口令 X-Gateway-Internal-Token。按「先带后验」分两步上线：
 *   survey.gateway_token_enforce=false（默认）：缺口令 / 口令不对只记 warning（每分钟每种情况最多一条），请求照常处理；
 *   =true：拒绝；本服务自己没配口令时同样拒绝，不放行。
 */
class RequireGatewayContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('survey.gateway_token', '');
        $given = (string) $request->headers->get('X-Gateway-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            $why = $expected === '' ? 'not_configured' : ($given === '' ? 'missing' : 'mismatch');
            if ((bool) config('survey.gateway_token_enforce', false)) {
                Log::warning('survey.gateway_token.rejected', ['why' => $why, 'path' => $request->path()]);

                return response()->json(['code' => 'GATEWAY_TOKEN_REQUIRED', 'message' => '仅限网关调用'], 401);
            }
            if (Cache::add('survey:gateway-token-warn:'.$why, 1, 60)) {
                Log::warning('survey.gateway_token.not_enforced', ['why' => $why, 'path' => $request->path()]);
            }
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少租户上下文'], 401);
        }

        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $name = (string) $request->headers->get('X-User-Name', '');
        $request->attributes->set('user_name', $name !== '' ? rawurldecode($name) : null);

        return $next($request);
    }
}
