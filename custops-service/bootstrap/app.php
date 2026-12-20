<?php

use App\Http\Middleware\RequireGatewayToken;
use App\Support\CustopsException;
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
        // 只监听 127.0.0.1，前面是网关；真实客户端 IP 从 X-Forwarded-For 取（审计用）
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        // 框架默认把限流排在最前面，那时还没认出是哪家企业、谁，所有人会共用一个计数；这里让认身份的先跑（S06-7）
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, RequireGatewayToken::class);
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, \App\Http\Middleware\SupportViewGate::class);
        // Y3 只读代查看：support.gate = 企业端 / 网关内部口 / 平台端开关闸门（App\Http\Middleware\SupportViewGate）
        $middleware->alias(['gateway.token' => RequireGatewayToken::class, 'support.gate' => \App\Http\Middleware\SupportViewGate::class]);
        $middleware->group('custops.admin', ['gateway.token', 'throttle:custops-api']);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->report(function (CustopsException $e) {
            return $e->status >= 500;
        });
        // 统一返回 {code, message, data}
        $exceptions->render(function (CustopsException $e, Request $request) {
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
            $code = $status === 404 ? 'NOT_FOUND' : 'HTTP_'.$status;

            return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status, [], JSON_UNESCAPED_UNICODE);
        });
        $exceptions->render(function (Throwable $e, Request $request) {
            if (config('app.debug') || ! $request->is('api/*')) {
                return null;
            }

            return response()->json(['code' => 'INTERNAL_ERROR', 'message' => '服务内部错误', 'data' => null], 500, [], JSON_UNESCAPED_UNICODE);
        });
    })->create();
