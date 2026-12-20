<?php

use App\Http\Middleware\RequireGatewayAdmin;
use App\Http\Middleware\RequireInternalToken;
use App\Log\LogException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // 只监听 127.0.0.1，前面只有网关和本机各服务
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        // 框架默认把限流排在最前面，那时还没认出是哪家企业、谁，所有人会共用一个计数；这里让认身份的先跑（S06-7）
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, RequireInternalToken::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, RequireGatewayAdmin::class);
        $middleware->alias([
            'log.internal' => RequireInternalToken::class,
            'log.admin' => RequireGatewayAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->report(function (LogException $e) {
            return $e->status >= 500;
        });
        // 统一返回 {code, message, data}（与 billing / partner 同形状）
        $exceptions->render(function (LogException $e, Request $request) {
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
                    413 => '请求体太大',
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
