<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * 业务接口只接受网关转来的请求：校验 X-Gateway-Internal-Token（审计 Z-090）。
 *
 * 背景：本服务完全信任 X-Company-Id / X-User-Id，以前唯一的边界是「只监听 127.0.0.1」——
 * 本机任何进程（别的 fpm 池、能带头的 SSRF）都能冒充任意企业的任意成员。
 *
 * 分两步上线（修复计划 2.1「先带后验」）：
 *   - atomic.gateway_token_enforce=false（默认）：缺口令 / 口令不对只记一条 warning，请求照常处理。
 *     等日志里不再有告警（说明网关已经带上了），再把开关打开。
 *   - =true：不对就 401；本服务没配口令也拒绝，不放行。
 * X-Ai-Internal-Token 在这里不算数（复核 R2-19）：那把口令 hardsys 也持有，只该在内部分组有效；
 * 发布器回环、hardsys、网关的内部调用走的都是内部分组的路由，用不到业务路由。
 */
class RequireGatewayToken
{
    public const HEADER = 'X-Gateway-Internal-Token';

    public function handle(Request $request, Closure $next): Response
    {
        $verdict = $this->verdict($request);
        // 客户端自带的口令头到此为止，不往控制器里带
        if ($verdict === 'ok') {
            return $next($request);
        }

        if (! (bool) config('atomic.gateway_token_enforce', false)) {
            $this->warnOnce($request, $verdict);

            return $next($request);
        }

        return response()->json([
            'code' => 'GATEWAY_TOKEN_INVALID',
            'message' => '请求必须经由网关转发。',
        ], 401);
    }

    /** @return 'ok'|'unconfigured'|'missing'|'mismatch' */
    private function verdict(Request $request): string
    {
        $expected = (string) config('atomic.gateway_token');
        if ($expected === '') {
            return 'unconfigured';
        }
        $given = (string) $request->headers->get(self::HEADER, '');
        if ($given === '') {
            return 'missing';
        }

        return hash_equals($expected, $given) ? 'ok' : 'mismatch';
    }

    /** 开关没开时的告警：同一种原因每分钟最多一条，免得把日志刷爆；不记口令值 */
    private function warnOnce(Request $request, string $verdict): void
    {
        try {
            if (! Cache::add('ai_gateway_token_warn:'.$verdict, 1, 60)) {
                return;
            }
        } catch (\Throwable) {
            // 缓存不可用时宁可多记
        }
        Log::warning('ai.gateway_token.not_enforced', [
            'reason' => $verdict,
            'method' => $request->method(),
            'route' => $request->route()?->uri(),
            'ip' => $request->ip(),
        ]);
    }
}
