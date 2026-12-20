<?php

use App\Http\Middleware\MarketContext;
use App\Http\Middleware\RequireFeature;
use App\Http\Middleware\RequireGatewayToken;
use App\Http\Middleware\RequireInternalToken;
use App\Http\Middleware\RequirePlatformAdmin;
use App\Support\MarketException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// 内部口令检查的共用包（S19 M2）。放在这里而不是 providers.php：开了配置缓存时那个文件不执行
if (is_file($guard = dirname(__DIR__, 2).'/packages/jdy-internal-guard/load.php')) {
    require_once $guard;
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // 只监听 127.0.0.1，前面是网关；真实客户端 IP 从 X-Forwarded-For 取（审计日志用）
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        // 框架默认把限流排在最前面，那时还没认出是哪家企业、谁，所有人会共用一个计数；这里让认身份的先跑（S06-7）
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, RequireGatewayToken::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, RequireInternalToken::class);
        // 市场契约 §4.1：MA 提供的中间件，各模块路由文件直接用这些别名
        $middleware->alias([
            'gateway.token' => RequireGatewayToken::class,
            'internal.token' => RequireInternalToken::class,
            'platform.admin' => RequirePlatformAdmin::class,
            'market.context' => MarketContext::class,
            'feature' => RequireFeature::class,
        ]);
        // 常用组合：企业 / 伙伴端、平台端、内部
        $middleware->group('market.web', ['gateway.token', 'market.context', 'throttle:market-api']);
        $middleware->group('market.admin', ['gateway.token', 'platform.admin', 'market.context', 'throttle:market-api']);
        $middleware->group('market.internal', ['internal.token', 'throttle:market-internal']);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // 业务拒绝（< 500）是正常结果，只记一行 info，不带堆栈
        $exceptions->report(function (MarketException $e) {
            if ($e->status >= 500) {
                return true;
            }
            \Illuminate\Support\Facades\Log::info('market.rejected', ['code' => $e->errorCode, 'status' => $e->status, 'message' => $e->getMessage()]);

            return false;
        });
        // 统一返回 {code, message, data}（契约 §2）
        $exceptions->render(function (MarketException $e, Request $request) {
            return response()->json(['code' => $e->errorCode, 'message' => $e->getMessage(), 'data' => $e->data], $e->status, [], JSON_UNESCAPED_UNICODE);
        });
        $exceptions->render(function (ValidationException $e, Request $request) {
            return response()->json([
                'code' => 'VALIDATION_FAILED',
                'message' => '请求参数不完整或格式不对：'.implode('、', array_keys($e->errors())),
                'data' => ['errors' => $e->errors()],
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
                    429 => '操作太频繁，请稍后再试',
                    default => '请求失败',
                };
            }

            return response()->json(['code' => $status === 404 ? 'NOT_FOUND' : 'HTTP_'.$status, 'message' => $message, 'data' => null], $status, [], JSON_UNESCAPED_UNICODE);
        });
        $exceptions->render(function (Throwable $e, Request $request) {
            if (config('app.debug') || ! $request->is('api/*')) {
                return null;
            }

            return response()->json(['code' => 'INTERNAL_ERROR', 'message' => '服务内部错误', 'data' => null], 500, [], JSON_UNESCAPED_UNICODE);
        });
    })->create();
