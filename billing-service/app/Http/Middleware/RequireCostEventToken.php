<?php

namespace App\Http\Middleware;

use App\Billing\Support\Api;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 成本埋点上报口（POST /internal/billing/cost-events）专用口令：请求头 X-Cost-Event-Token。
 * 每个上报的服务一把口令（COST_EVENT_TOKENS="users-service:口令1,site-service:口令2"），服务身份由口令定，不信调用方自报的 X-Service-Name。
 * 没配口令时一律 403；公共内部口令、统一点数的成本口令（BILLING_COST_TOKEN）都进不来（配置成同一个值也不认）。
 */
class RequireCostEventToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $given = (string) $request->headers->get('X-Cost-Event-Token', '');
        $service = $given !== '' ? self::serviceFor($given) : null;
        if ($service === null) {
            return Api::fail('BILLING_FORBIDDEN', '成本上报口令不对', 403);
        }
        $request->attributes->set('caller', $service);
        $request->attributes->set('service', $service);

        return $next($request);
    }

    /** @return array<string, string> 服务名 => 口令 */
    public static function tokens(): array
    {
        $out = [];
        foreach (explode(',', (string) config('cost.event_tokens', '')) as $pair) {
            $pair = trim($pair);
            $at = strpos($pair, ':');
            if ($at === false) {
                continue;
            }
            $svc = trim(substr($pair, 0, $at));
            $tok = trim(substr($pair, $at + 1));
            if (preg_match('/^[a-z0-9][a-z0-9_-]{1,47}$/', $svc) === 1 && strlen($tok) >= 24) {
                $out[$svc] = $tok;
            }
        }

        return $out;
    }

    private static function serviceFor(string $given): ?string
    {
        $shared = array_filter([(string) config('billing.internal_token'), (string) config('points.cost_token'), (string) config('billing.gateway_token')]);
        foreach ($shared as $t) {
            if (hash_equals($t, $given)) {
                return null;
            }
        }
        foreach (self::tokens() as $svc => $tok) {
            if (hash_equals($tok, $given)) {
                return $svc;
            }
        }

        return null;
    }
}
