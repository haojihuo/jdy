<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 业务接口只接受网关透传的租户上下文（X-Company-Id / X-User-Id）。
 *
 * 这两个头谁都能伪造，所以网关另带一把内部口令 X-Gateway-Internal-Token（审计 Z-006 / Z-090）：
 *   - GATEWAY_TOKEN_ENFORCE=false（默认）：缺口令或口令不对只记一条 warning，请求照常处理。
 *     这样本服务可以先于网关上线；等日志里不再出现告警（说明网关已经带上），再把开关打开。
 *   - GATEWAY_TOKEN_ENFORCE=true：口令不对一律 401；本服务自己没配口令时也拒绝，不当成「不用校验」。
 * 口令校验通过会在 request attributes 里记 gateway_verified=true，
 * 后面「是不是企业管理员」这类由网关盖的头只在这个前提下才认。
 */
class RequireGatewayContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('weboffice.gateway_token');
        $given = (string) $request->headers->get('X-Gateway-Internal-Token', '');
        $verified = $expected !== '' && $given !== '' && hash_equals($expected, $given);

        if (! $verified) {
            $reason = $expected === '' ? 'token_not_configured' : ($given === '' ? 'token_missing' : 'token_mismatch');
            if ((bool) config('weboffice.gateway_token_enforce')) {
                Log::warning('weboffice.gateway_token.rejected', ['reason' => $reason, 'path' => $request->path()]);

                return response()->json(['code' => 'GATEWAY_TOKEN_INVALID', 'message' => '请求没有经过网关'], 401);
            }
            // 只记原因和路径，不记口令值
            Log::warning('weboffice.gateway_token.not_enforced', ['reason' => $reason, 'path' => $request->path()]);
        }

        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $userId = (int) $request->headers->get('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少租户上下文'], 401);
        }

        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $request->attributes->set('gateway_verified', $verified);
        // 管理员标记只在口令校验通过时才认：没验过口令的请求里，这个头和身份头一样可以随手伪造
        $request->attributes->set('is_admin', $verified && in_array((string) $request->headers->get('X-User-Is-Admin', ''), ['1', 'true'], true));
        $request->attributes->set('is_super_admin', $verified && (string) $request->headers->get('X-User-Is-Super-Admin', '') === '1');
        $name = (string) $request->headers->get('X-User-Name', '');
        $request->attributes->set('user_name', $name !== '' ? rawurldecode($name) : null);

        return $next($request);
    }
}
