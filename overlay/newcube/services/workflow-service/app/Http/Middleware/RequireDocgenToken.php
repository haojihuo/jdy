<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件：单据生成内部接口的口令检查（和 forms-service、company-service 那边是同一个口令、同一种写法）。
 * 口令没配（空）一律拒绝，不是放行；比较用 hash_equals。
 */
class RequireDocgenToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('docgen.internal_token', '');
        $given = (string) $request->header('X-Docgen-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'FORBIDDEN', 'message' => 'internal token mismatch'], 403);
        }

        return $next($request);
    }
}
