<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（合作伙伴 G 包）：沙箱企业建 / 销毁内部口**无条件**验 X-Internal-Service-Token。
 * 不跟全局 INTERNAL_TOKEN_ENFORCE 的先带后验：销毁 = DROP 一个租户库，口令没配置时整组关掉。
 */
class Jdy2SandboxInternalToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('services.internal.token', '');
        $given = (string) $request->headers->get('X-Internal-Service-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'INTERNAL_TOKEN_REQUIRED', 'message' => 'internal service token required', 'data' => null], 403);
        }

        return $next($request);
    }
}
