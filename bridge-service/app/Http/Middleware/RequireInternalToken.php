<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * /admin/*：只给运维排障用。必须带 X-Internal-Token == BRIDGE_INTERNAL_TOKEN（nginx 反代过来的公网请求没有这个口令进不来）。
 *
 * 审计 Z-096：这组路由经 /bridge-api/ 公网可达。口令错的请求按 IP 计数，1 分钟内错 10 次就先 429，
 * 不再比对口令（防在线猜口令）；口令对的请求不计数，不影响网关的正常调用。
 */
class RequireInternalToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $failKey = 'bridge-internal-fail:'.$request->ip();
        // 本机直连（网关查套餐锁）不参与计数：否则本机任一进程发 10 个错口令，网关就查不到套餐、把已绑定企业全判成只读。
        // 公网请求经 nginx 进来带 X-Forwarded-For，ip() 是真实来源，不会落到 127.0.0.1
        $local = in_array($request->ip(), ['127.0.0.1', '::1'], true);
        if (! $local && RateLimiter::tooManyAttempts($failKey, 10)) {
            return response()->json(['ok' => false, 'code' => 'HTTP_429', 'message' => '操作太频繁，请稍后再试'], 429);
        }
        $expected = (string) config('bridge.internal_token', '');
        $given = (string) $request->header('X-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            if (! $local) {
                RateLimiter::hit($failKey, 60);
            }
            Log::warning('bridge.internal_token_rejected', ['path' => $request->path(), 'ip' => $request->ip(), 'has_token' => $given !== '']);

            return response()->json(['ok' => false, 'code' => 'FORBIDDEN', 'message' => '仅限内部调用'], 403);
        }

        return $next($request);
    }
}
