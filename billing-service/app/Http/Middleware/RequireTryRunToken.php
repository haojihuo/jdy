<?php

namespace App\Http\Middleware;

use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** 试用间登记专用口令 X-TryRun-Token，挂在 billing.internal 后面。没配、或者和别的入站口令配成一样的，一律拒：共用口令等于没有分调用方。 */
class RequireTryRunToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $want = (string) config('billing_tryrun.caller_token');
        $others = [config('billing.internal_token'), config('billing.partner_caller_token'), config('billing.market_caller_token'), config('billing.gateway_token')];
        $given = (string) $request->headers->get('X-TryRun-Token', '');
        if ($want === '' || $given === '' || in_array($want, array_map('strval', $others), true) || ! hash_equals($want, $given)) {
            return Api::fail('BILLING_FORBIDDEN', '内部口令不对', 403);
        }
        $request->attributes->set('caller', 'tryrun');
        $request->attributes->set('service', 'tryrun');
        $request->attributes->set('company_id', 0);
        $request->attributes->set('user_id', 0);

        return $next($request);
    }
}
