<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托内部接口**无条件**验 X-Internal-Service-Token。
 * 不跟全局 INTERNAL_TOKEN_ENFORCE（还在先带后验阶段）：建影子成员 = 让外部人员进客户企业，口令没配置时整组关掉。
 */
class Jdy2DelegationInternalToken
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
