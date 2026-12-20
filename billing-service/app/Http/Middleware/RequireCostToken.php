<?php

namespace App\Http\Middleware;

use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 成本核算器专用口令（统一点数 feed / costs，PT 交接单 §4）：请求头 X-Billing-Cost-Token = BILLING_COST_TOKEN。
 * 没配口令时一律拒绝；公共内部口令（X-Billing-Internal-Token）进不来。
 */
class RequireCostToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $want = (string) config('points.cost_token');
        $given = (string) $request->headers->get('X-Billing-Cost-Token', '');
        if ($want === '' || $given === '' || ! hash_equals($want, $given)) {
            return Api::fail('BILLING_FORBIDDEN', '成本核算口令不对', 403);
        }
        $request->attributes->set('caller', 'cost-accounting');
        $request->attributes->set('service', 'cost-accounting');

        return $next($request);
    }
}
