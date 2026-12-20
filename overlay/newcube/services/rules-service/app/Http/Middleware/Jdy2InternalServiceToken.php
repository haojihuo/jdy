<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 Z-036）：rules-service 的服务间口令检查，全局中间件。
 *
 * rules-service 管平台套餐（增删改都在这里），上游没有任何鉴权，只靠「只监听 127.0.0.1」。
 * 本机上任何能发 HTTP 的代码都能改套餐的限额和功能开关。
 *
 * 规则：api/* 全部要求请求头 X-Internal-Service-Token 等于 INTERNAL_SERVICE_TOKEN（/up 健康检查不管）。
 * 调用方：网关（转发时带）、company-service（overlay 在 HTTP 客户端层统一带）。
 *
 * 「先带后验」：INTERNAL_TOKEN_ENFORCE 默认关，这时缺口令 / 口令错只记告警、请求照常处理；
 * 观察日志确认调用方都带上之后，再由人把开关打开。开关打开而口令没配置时一律拒绝，不放行。
 */
class Jdy2InternalServiceToken
{
    private const HEADER = 'X-Internal-Service-Token';

    /** 同一条路由的告警每这么多秒最多记一条，免得开关关着的阶段把日志刷爆 */
    private const WARN_INTERVAL_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->needsToken($request)) {
            return $next($request);
        }

        $expected = (string) config('jdy2.internal_token', '');
        $given = (string) $request->headers->get(self::HEADER, '');
        if ($expected !== '' && $given !== '' && hash_equals($expected, $given)) {
            return $next($request);
        }

        $reason = $expected === '' ? 'not_configured' : ($given === '' ? 'missing' : 'mismatch');
        $enforce = (bool) config('jdy2.internal_token_enforce', false);
        $this->warn($request, $reason, $enforce);

        if (! $enforce) {
            return $next($request);
        }

        return response()->json([
            'code' => 'INTERNAL_TOKEN_REQUIRED',
            'message' => 'internal service token required',
        ], 403);
    }

    private function needsToken(Request $request): bool
    {
        return $request->is('api/*');
    }

    private function warn(Request $request, string $reason, bool $enforce): void
    {
        // 路径里的数字 id 归一掉，否则每个企业 / 每个人各算一条，限频就不起作用了
        $path = (string) preg_replace('#/\d+#', '/{n}', $request->path());
        try {
            $key = 'jdy2:itok-warn:'.sha1($request->method().' '.$path.' '.$reason);
            if (! Cache::add($key, 1, self::WARN_INTERVAL_SECONDS)) {
                return;
            }
        } catch (Throwable) {
            // 缓存不可用就每次都记，不能因为限频失败把告警吞掉
        }

        // 不记口令值；记来源地址和 UA 是为了找出还没带口令的调用方
        Log::warning('jdy2.internal_token.'.$reason, [
            'method' => $request->method(),
            'path' => $path,
            'remote' => $request->ip(),
            'user_agent' => substr((string) $request->userAgent(), 0, 80),
            'enforced' => $enforce,
        ]);
    }
}
