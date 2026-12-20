<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台网关 → 控制面的上下文（与 ai-service 同一套）：X-Company-Id / X-User-Id / X-User-Name(rawurlencode)。
 * 控制面只监听 127.0.0.1，这些头只能由平台网关的 bridge 打上；配置了 HS_BRIDGE_TOKEN 时再多校一道。
 */
class PlatformContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('hardsys.bridge_token');
        if ($expected === '' && app()->environment('production')) {
            // 生产环境没配口令就拒绝（审计 Z-156）：不能只靠「监听本机」——本机任何进程都能伪造 X-Company-Id / X-User-Id
            return response()->json(['code' => 'HS_BRIDGE_NOT_CONFIGURED', 'message' => '控制面未配置 HS_BRIDGE_TOKEN，拒绝服务'], 503);
        }
        if ($expected !== '' && ! hash_equals($expected, (string) $request->header('X-HS-Bridge-Token', ''))) {
            return response()->json(['code' => 'HS_BRIDGE_ONLY', 'message' => '只能经平台网关访问'], 403);
        }
        $companyId = (int) $request->header('X-Company-Id', 0);
        $userId = (int) $request->header('X-User-Id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少企业 / 用户上下文'], 401);
        }
        $request->attributes->set('company_id', $companyId);
        $request->attributes->set('user_id', $userId);
        $name = (string) $request->header('X-User-Name', '');
        $request->attributes->set('user_name', $name !== '' ? rawurldecode($name) : null);

        return $next($request);
    }
}
