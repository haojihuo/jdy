<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（Y2 客户运维动作）：customer-ops 路由专用口令检查。
 * 只认 X-Custops-Ops-Token = .env JDY2_CUSTOPS_OPS_TOKEN；不认网关转发时会自动附带的 X-Internal-Service-Token（custops 两把都带，
 * 后者只为过本服务全局「先带后验」守卫）。一律强制验：口令没配置也拒绝（fail-closed）。调用方只有 custops-service。
 */
class Jdy2CustomerOpsToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('jdy2_customer_ops.token', '');
        $given = (string) $request->headers->get('X-Custops-Ops-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'CUSTOPS_OPS_FORBIDDEN', 'message' => '只接受客户中心运维服务调用', 'data' => null], 403, [], JSON_UNESCAPED_UNICODE);
        }

        return $next($request);
    }
}
