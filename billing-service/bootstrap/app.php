<?php

use App\Billing\Support\BillingException;
use App\Http\Middleware\RequireFinance;
use App\Http\Middleware\RequireGatewayContext;
use App\Http\Middleware\RequireGatewayToken;
use App\Http\Middleware\RequireInternalCaller;
use App\Http\Middleware\RequireInternalToken;
use App\Http\Middleware\RequirePlatformAdmin;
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
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, RequireGatewayContext::class);
        $middleware->alias([
            'billing.internal' => RequireInternalToken::class,
            'billing.caller' => RequireInternalCaller::class,
            'billing.gateway' => RequireGatewayContext::class,
            'billing.gateway_token' => RequireGatewayToken::class,
            'billing.finance' => RequireFinance::class,
            'billing.platform' => RequirePlatformAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // 业务拒绝（402 额度 / 余额、403 权限 / 功能、409 冲突、422 参数等 < 500）是正常结果，不按 ERROR 带堆栈记日志：
        // 只记一行 info（码、状态、消息），停止默认上报。5xx（如 BILLING_UNAVAILABLE）照常按错误上报。
        $exceptions->report(function (BillingException $e) {
            if ($e->status >= 500) {
                return true; // 继续默认上报
            }
            \Illuminate\Support\Facades\Log::info('billing.rejected', ['code' => $e->errorCode, 'status' => $e->status, 'message' => $e->getMessage()]);

            return false;
        });
        // 统一返回 {code, message, data}（契约 §5）；§5.1 的错误码和 HTTP 状态各服务会原样透给前端
        $exceptions->render(function (BillingException $e, Request $request) {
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
            if ($message === '' || str_starts_with($message, 'The route ')) {
                $message = match ($status) {
                    404 => '资源不存在',
                    403 => '没有权限',
                    401 => '未登录',
                    405 => '不支持这个请求方法',
                    429 => '操作太频繁，请稍后再试',
                    default => '请求失败',
                };
            }
            $code = match ($status) {
                404 => 'NOT_FOUND',
                default => 'HTTP_'.$status,
            };

            return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status, [], JSON_UNESCAPED_UNICODE);
        });
        $exceptions->render(function (Throwable $e, Request $request) {
            if (config('app.debug') || ! $request->is('api/*')) {
                return null;
            }

            return response()->json(['code' => 'INTERNAL_ERROR', 'message' => '服务内部错误', 'data' => null], 500, [], JSON_UNESCAPED_UNICODE);
        });
    })->create();
