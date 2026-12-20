<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：委托回滚内部口只认 X-Partner-Internal-Token（无条件；口令没配置 = 关闭）。
 */
class Jdy2RequirePartnerToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('jdy2_delegation.partner_internal_token', '');
        $given = (string) $request->headers->get('X-Partner-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'INTERNAL_TOKEN_REQUIRED', 'message' => 'partner internal token required', 'data' => null], 403);
        }

        return $next($request);
    }
}
