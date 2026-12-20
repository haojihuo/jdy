<?php

namespace App\Http\Middleware;

use App\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 契约 §2「各服务 → market」：X-Market-Internal-Token + X-Service-Name。口令没配置时一律拒绝。网关不对外转发 /api/v1/internal/market/**。
 *
 *   internal.token                   公共内部口令 MARKET_INTERNAL_TOKEN（installer、partner、ai、docgen…）
 *   internal.token:billing-callback  只认 billing 回调专用口令 MARKET_BILLING_CALLBACK_TOKEN；公共口令进不来（照 partner X1）
 *   internal.token:installer         只认 installer 专用口令 INSTALLER_MARKET_TOKEN（与 installer 市场口同一把，两边 .env 已配对）；
 *                                    installer-events、install-token/verify 用（ME：S4，公共口令持有方不能伪造安装成功 / 交付事件）
 *   internal.token:gateway           网关调的读口（menu-context、runtime-snapshot）：公共内部口令或网关口令（X-Market-Gateway-Token）都认，
 *                                    因为网关侧 .env 只确定有 MARKET_GATEWAY_TOKEN（MG 用哪把都能通）
 */
class RequireInternalToken
{
    public function handle(Request $request, Closure $next, ?string $caller = null): Response
    {
        $ok = false;
        if ($caller === 'billing-callback') {
            $ok = self::eq((string) config('market.billing_callback_token'), (string) $request->headers->get('X-Market-Internal-Token', ''));
        } elseif ($caller === 'installer') {
            $ok = self::eq((string) config('market.installer.token'), (string) $request->headers->get('X-Market-Internal-Token', ''));
        } else {
            $ok = self::eq((string) config('market.internal_token'), (string) $request->headers->get('X-Market-Internal-Token', ''));
            if (! $ok && $caller === 'gateway') {
                $ok = self::eq((string) config('market.gateway_token'), (string) $request->headers->get('X-Market-Gateway-Token', ''));
            }
        }
        if (! $ok) {
            return Api::fail('MARKET_FORBIDDEN', '内部口令不对', 403);
        }
        $service = $caller === 'billing-callback' ? 'billing-service' : ($caller === 'installer' ? 'installer-service' : mb_substr((string) $request->headers->get('X-Service-Name', ''), 0, 48));
        $request->attributes->set('service', $service ?: ($caller === 'gateway' ? 'gateway' : ''));

        return $next($request);
    }

    private static function eq(string $expected, string $given): bool
    {
        return $expected !== '' && $given !== '' && hash_equals($expected, $given);
    }
}
