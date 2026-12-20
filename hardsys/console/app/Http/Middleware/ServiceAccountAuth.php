<?php

namespace App\Http\Middleware;

use App\Models\HsAudit;
use App\Models\HsServiceAccount;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 沙箱 → 网关的内部 SDK 通道（方案 §4.2「对内」）：
 *   - 只接受来自 unix socket 站点的请求（nginx 给 fastcgi_param HS_INTERNAL_CHANNEL=1）
 *   - Authorization: Bearer <服务账号 token>；每套系统一个账号，企业隔离在这里定（不信沙箱传来的 company_id）
 */
class ServiceAccountAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        if ((string) $request->server('HS_INTERNAL_CHANNEL', '') !== '1' && ! app()->runningUnitTests()) {
            return response()->json(['code' => 'HS_INTERNAL_ONLY', 'message' => '内部通道专用'], 404);
        }
        $token = (string) $request->bearerToken();
        $account = HsServiceAccount::findByToken($token);
        if ($account === null || $account->system === null) {
            HsAudit::record('service', 'sdk.auth', ['ip' => $request->ip()], 'denied', null, ['prefix' => substr($token, 0, 12)]);

            return response()->json(['code' => 'HS_BAD_SERVICE_TOKEN', 'message' => '服务账号无效'], 401);
        }
        if ($account->last_used_at === null || $account->last_used_at->lt(now()->subMinute())) {
            $account->forceFill(['last_used_at' => now()])->save();
        }
        $request->attributes->set('service_account', $account);
        $request->attributes->set('system', $account->system);

        return $next($request);
    }
}
