<?php

namespace App\Modules\CustomerOps\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Y2 客户运维内部接口的口令检查：只认 X-Custops-Ops-Token = config customer_ops.token（.env JDY2_CUSTOPS_OPS_TOKEN）。
 * 不认本服务原有的内部口令 / 网关口令；口令没配一律 403（fail-closed）。调用方只有 custops-service。
 */
class RequireCustopsOpsToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = trim((string) config('customer_ops.token', ''));
        $given = (string) $request->headers->get('X-Custops-Ops-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'CUSTOPS_OPS_FORBIDDEN', 'message' => '只接受客户中心运维服务调用', 'data' => null], 403, [], JSON_UNESCAPED_UNICODE);
        }

        return $next($request);
    }
}
