<?php

namespace App\Http\Middleware;

use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 内部接口（/api/v1/internal/billing/*）：各自研服务调用，带 X-Billing-Internal-Token（§2）。
 * 口令没配置时一律拒绝，不因为「没配」而放行。企业号取 X-Company-Id（/entitlements/{companyId} 取路径）。
 *
 * X1 复核修复（R1 P1-4）：口令分调用方。
 *   - 公共口令 BILLING_INTERNAL_TOKEN（12 个服务共用）→ caller = shared，service 取自报的 X-Service-Name（只作记录）；
 *   - 伙伴专用口令 BILLING_PARTNER_CALLER_TOKEN（只有 partner-service 有）→ caller = partner-service，service 固定为 partner-service。
 * 伙伴资金 / 权益路由再挂 billing.caller:partner-service（RequireInternalCaller），公共口令进不去。
 *   - 市场专用口令 BILLING_MARKET_CALLER_TOKEN（只有 market-service 有，product/15 §2）→ caller = market-service；
 *     市场资金路由挂 billing.caller:market-service。
 */
class RequireInternalToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $given = (string) $request->headers->get('X-Billing-Internal-Token', '');
        $shared = (string) config('billing.internal_token');
        $partner = (string) config('billing.partner_caller_token');
        $market = (string) config('billing.market_caller_token');
        $caller = null;
        if ($given !== '') {
            if ($partner !== '' && hash_equals($partner, $given)) {
                $caller = 'partner-service';
            } elseif ($market !== '' && hash_equals($market, $given)) {
                $caller = 'market-service';
            } elseif ($shared !== '' && hash_equals($shared, $given)) {
                $caller = 'shared';
            }
        }
        if ($caller === null) {
            return Api::fail('BILLING_FORBIDDEN', '内部口令不对', 403);
        }
        $request->attributes->set('caller', $caller);
        $request->attributes->set('company_id', (int) $request->headers->get('X-Company-Id', 0));
        $request->attributes->set('user_id', (int) $request->headers->get('X-User-Id', 0));
        $self = mb_substr((string) $request->headers->get('X-Service-Name', ''), 0, 48);
        $request->attributes->set('service', $caller === 'shared' ? $self : $caller);

        return $next($request);
    }
}
