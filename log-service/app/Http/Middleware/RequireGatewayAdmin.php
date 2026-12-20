<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 平台端只读查询（/api/v1/log/admin/*）：只认网关转发（X-Log-Gateway-Token = LOG_GATEWAY_TOKEN），
 * 且网关已判定是平台管理员（X-Platform-Admin: 1，契约 D3：平台企业超管 + admin 白名单，由网关 Jdy2PlatformRouteGuard 判）。
 * X-User-Id 必须 > 0：每次查询都要记「谁看的」。
 */
class RequireGatewayAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('logcenter.gateway_token');
        $given = (string) $request->headers->get('X-Log-Gateway-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return self::fail('LOG_FORBIDDEN', '只接受网关转发的请求', 403);
        }
        if ((string) $request->headers->get('X-Platform-Admin', '') !== '1') {
            return self::fail('LOG_PLATFORM_ONLY', '只有平台管理员能查看日志', 403);
        }
        $uid = (int) $request->headers->get('X-User-Id', 0);
        if ($uid <= 0) {
            return self::fail('LOG_USER_REQUIRED', '缺少操作人', 401);
        }
        $request->attributes->set('user_id', $uid);
        $request->attributes->set('company_id', max(0, (int) $request->headers->get('X-Company-Id', 0)));

        return $next($request);
    }

    private static function fail(string $code, string $message, int $status): Response
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
