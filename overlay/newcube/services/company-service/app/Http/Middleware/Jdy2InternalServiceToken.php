<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 Z-036 / Z-142 / Z-140）：company-service 的服务间口令检查，全局中间件。
 *
 * company-service 没有任何一条路由自己验用户身份：它完全相信请求头里的 X-Company-Id / X-User-Id，
 * 上游只靠「只监听 127.0.0.1」保护。本机上任何能发 HTTP 的代码都能以任意企业、任意人的身份改企业、
 * 改成员、读公众号密钥、写管理员权限（admin-perm）。
 *
 * 规则：
 *  - 不是 api/* 的（/up 健康检查）：不管。
 *  - api/v1/internal/bridge/*：身份桥有自己的口令（X-Internal-Token，在控制器里验），而且 bridge-service 手里没有
 *    INTERNAL_SERVICE_TOKEN，所以不重复要求。
 *  - 其余全部要求请求头 X-Internal-Service-Token 等于 INTERNAL_SERVICE_TOKEN。
 *    包括 api/v1/internal/docgen/*：docgen-service 两把口令都带（公共内部口令 + 它自己的 X-Docgen-Internal-Token，
 *    后者仍由路由上的 RequireDocgenToken 无条件验）。这里只验口令，不要求 X-Company-Id / X-User-Id ——
 *    PUT internal/docgen/column-locks 是跨企业整批对账，本来就不带身份头。
 *    调用方：网关（转发时带）、users-service（overlay 在 HTTP 客户端层统一带）、以及直接调本服务的自研服务。
 *
 * 「先带后验」：INTERNAL_TOKEN_ENFORCE 默认关，这时缺口令 / 口令错只记告警、请求照常处理；
 * 观察日志确认所有调用方都带上之后，再由人把开关打开。开关打开而口令没配置时一律拒绝，不放行。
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

        $expected = (string) config('services.internal.token', '');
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
        if (! $request->is('api/*')) {
            return false;
        }

        return ! $request->is('api/v1/internal/bridge/*');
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
