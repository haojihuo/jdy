<?php

namespace App\Modules\Distribution\Http\Middleware;

use App\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 未登录落地口（/api/v1/market/public/distribution/land）：只认网关口令，不要求企业 / 用户上下文（买家还没登录）。
 * 有 X-Company-Id / X-User-Id 也只当参考，不据此记归因（归因必须走登录后的 market.web 口）。
 */
final class GatewayOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('market.gateway_token');
        $given = (string) $request->headers->get('X-Market-Gateway-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return Api::fail('MARKET_FORBIDDEN', '只接受网关转发的请求', 403);
        }

        return $next($request);
    }
}
