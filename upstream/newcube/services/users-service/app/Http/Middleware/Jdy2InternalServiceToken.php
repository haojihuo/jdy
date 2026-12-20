<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（审计修复 Z-036）：users-service 的服务间口令检查，全局中间件。
 *
 * 上游只靠「只监听 127.0.0.1」保护这些接口：按手机号代开账号、把任意人写成任意企业的成员 / 超管、
 * 踢掉整个企业的会话……本机上任何能发 HTTP 的代码（别的服务的 SSRF、被拿下的服务）都能直接调。
 *
 * 规则（按路由判断，不靠手抄路径清单，上游以后新增的非登录接口默认就在保护范围内）：
 *  - 不是 api/* 的（/up 健康检查）：不管。
 *  - 路由自己带 auth:sanctum 的：不管，它凭用户 Bearer 鉴权。
 *  - api/v1/auth/*：登录、注册、发码这些公开入口，不管。
 *  - api/v1/internal/bridge/*：身份桥自己的口令（X-Internal-Token）在控制器里验，不重复要求。
 *  - 其余全部要求请求头 X-Internal-Service-Token 等于 INTERNAL_SERVICE_TOKEN。
 *
 * 「先带后验」：INTERNAL_TOKEN_ENFORCE 默认关，这时缺口令 / 口令错只记告警、请求照常处理；
 * 观察日志确认网关和各调用方都带上之后，再由人把开关打开。开关打开而口令没配置时一律拒绝，不放行。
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
        if ($request->is('api/v1/auth/*') || $request->is('api/v1/internal/bridge/*')) {
            return false;
        }

        try {
            $route = Route::getRoutes()->match($request);
        } catch (Throwable) {
            // 没有这条路由 / 方法不对：交给框架回 404 / 405，这里不用管
            return false;
        }

        // 用 middleware()（路由和路由组上声明的名字）而不是 gatherMiddleware()：后者会为了取控制器中间件把控制器实例化一遍
        foreach ($route->middleware() as $name) {
            if (is_string($name) && str_starts_with($name, 'auth:sanctum')) {
                return false;
            }
        }

        return true;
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
