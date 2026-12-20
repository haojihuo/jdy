<?php

namespace App\Http\Middleware;

use App\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 内部接口：resolve 只认网关口令（X-Ops-Gateway-Token）；check / 2fa-check / map 只认业务服务口令（X-Ops-Internal-Token）。
 * 两把口令分开：业务服务拿不到网关那把，就冒充不了网关取员工画像。没配口令一律 403。
 */
class RequireInternalToken
{
    public function handle(Request $request, Closure $next, string $which = 'internal'): Response
    {
        [$conf, $header] = $which === 'gateway' ? ['ops.gateway_token', 'X-Ops-Gateway-Token'] : ['ops.internal_token', 'X-Ops-Internal-Token'];
        $expected = (string) config($conf, '');
        $given = (string) $request->headers->get($header, '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return Api::fail('OPS_INTERNAL_ONLY', '内部接口口令不对', 403);
        }

        return $next($request);
    }
}
