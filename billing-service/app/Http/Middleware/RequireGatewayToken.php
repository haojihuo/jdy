<?php

namespace App\Http\Middleware;

use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 只认网关转发的请求：X-Billing-Gateway-Token 必须等于 BILLING_GATEWAY_TOKEN，否则 403（§2）。
 * 支付回调（/api/v1/pay/notify/{channel}）只过这一层，真实性靠渠道验签。
 */
class RequireGatewayToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('billing.gateway_token');
        $given = (string) $request->headers->get('X-Billing-Gateway-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return Api::fail('BILLING_FORBIDDEN', '只接受网关转发的请求', 403);
        }

        return $next($request);
    }
}
