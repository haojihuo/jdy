<?php

use App\Site\Support\SiteException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// 内部口令检查的共用包（XH）。放在这里而不是 providers.php：开了配置缓存时那个文件不执行。包不在就跳过，服务照常启动
if (is_file($guard = dirname(__DIR__, 2).'/packages/jdy-internal-guard/load.php')) {
    require_once $guard;
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // 公开入口（/site-api/*、/site-preview/*）：不进 web 组（没有会话、没有 CSRF——它们本来就不靠 cookie），自己限流
        then: function (): void {
            \Illuminate\Support\Facades\Route::group([], base_path('routes/public.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // 只监听 127.0.0.1，前面是网关 / 公网 nginx；真实客户端 IP 从 X-Forwarded-For / X-Real-IP 取（限流、审计）
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        $middleware->alias([
            'site.gateway' => \App\Http\Middleware\RequireSiteGateway::class,
            'site.admin' => \App\Http\Middleware\RequireSiteAdmin::class,
            'site.platform.check' => \App\Http\Middleware\RequireSitePlatform::class,
            'site.feature' => \App\Http\Middleware\RequireSiteFeature::class,
            'site.site' => \App\Http\Middleware\ResolveSite::class,
            'site.enabled' => \App\Http\Middleware\RequireSiteEnabled::class,
        ]);
        // 扩展点（S1-接口 §7）：各包只用这几个组名
        $middleware->group('site.tenant', ['site.enabled', 'site.gateway', 'site.admin', 'throttle:site-api']);
        $middleware->group('site.platform', ['site.gateway', 'site.platform.check', 'throttle:site-api']);
        $middleware->group('site.public', ['site.enabled']);
        $middleware->group('site.preview', ['site.enabled', 'throttle:site-preview']);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->report(function (SiteException $e) {
            return $e->status >= 500;
        });
        $exceptions->render(function (SiteException $e, Request $request) {
            return response()->json(['code' => $e->errorCode, 'message' => $e->getMessage(), 'data' => $e->data], $e->status, [], JSON_UNESCAPED_UNICODE);
        });
        $exceptions->render(function (ValidationException $e, Request $request) {
            $errors = [];
            foreach ($e->errors() as $path => $msgs) {
                $errors[] = ['path' => (string) $path, 'code' => 'invalid', 'message' => (string) ($msgs[0] ?? '')];
            }

            return response()->json([
                'code' => 'SITE_INVALID',
                'message' => '请求参数不完整或格式不对：'.implode('、', array_keys($e->errors())),
                'data' => ['errors' => $errors],
            ], 422, [], JSON_UNESCAPED_UNICODE);
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            $status = $e->getStatusCode();
            $message = $e->getMessage();
            if ($message === '' || str_starts_with($message, 'The route ') || str_starts_with($message, 'No query results')) {
                $message = match ($status) {
                    404 => '资源不存在',
                    403 => '没有权限',
                    401 => '未登录',
                    405 => '不支持这个请求方法',
                    413 => '内容太大',
                    429 => '操作太频繁，请稍后再试',
                    default => '请求失败',
                };
            }
            $code = match ($status) {
                404 => 'NOT_FOUND',
                429 => 'TOO_MANY_REQUESTS',
                default => 'HTTP_'.$status,
            };
            $headers = $e->getHeaders();

            return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status, $headers, JSON_UNESCAPED_UNICODE);
        });
        $exceptions->render(function (Throwable $e, Request $request) {
            if (config('app.debug')) {
                return null;
            }
            if ($request->is('api/*') || $request->is('site-api/*')) {
                return response()->json(['code' => 'INTERNAL_ERROR', 'message' => '服务内部错误', 'data' => null], 500, [], JSON_UNESCAPED_UNICODE);
            }

            return null;
        });
    })->create();
