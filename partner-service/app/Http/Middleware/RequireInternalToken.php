<?php

namespace App\Http\Middleware;

use App\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 契约 §2「各服务 → partner-service」：X-Partner-Internal-Token + X-Service-Name。
 * 口令没配置时一律拒绝，不因为「没配」而放行。网关不对外转发 /api/v1/internal/partner/**。
 *
 * X1 复核修复（R1 P1-5）：口令按调用方分开。
 *   internal.token                  公共内部口令 PARTNER_INTERNAL_TOKEN（网关、users、forms… 共用）
 *   internal.token:billing-callback 只认 billing 的回调专用口令 PARTNER_BILLING_CALLBACK_TOKEN；公共口令进不来
 */
class RequireInternalToken
{
    public function handle(Request $request, Closure $next, ?string $caller = null): Response
    {
        $expected = $caller === 'billing-callback' ? (string) config('partner.billing_callback_token') : (string) config('partner.internal_token');
        $given = (string) $request->headers->get('X-Partner-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return Api::fail('PARTNER_FORBIDDEN', '内部口令不对', 403);
        }
        $request->attributes->set('service', $caller === 'billing-callback' ? 'billing-service' : mb_substr((string) $request->headers->get('X-Service-Name', ''), 0, 48));
        $request->attributes->set('company_id', (int) $request->headers->get('X-Company-Id', 0));
        $request->attributes->set('user_id', (int) $request->headers->get('X-User-Id', 0));

        return $next($request);
    }
}
