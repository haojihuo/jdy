<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托内部接口的口令检查，**无条件**生效。
 *
 * 全局的 Jdy2InternalServiceToken 还处在「先带后验」阶段（INTERNAL_TOKEN_ENFORCE 默认关，缺口令只告警）。
 * 委托授权、换取码预登记等于直接决定「外部人员能不能进客户企业」，不能跟着那个开关一起放行：
 * 口令没配置或不对一律 403。调用方只有 partner-service / G 包，它们上线时一定带口令。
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
