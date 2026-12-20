<?php

use App\Http\Middleware\RequireGatewayContext;
use App\Http\Middleware\ResolveActor;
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
        // 只监听 127.0.0.1，前面是网关 / 5174 nginx；真实客户端 IP 从 X-Forwarded-For 取
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        // 框架默认把限流排在最前面，那时还没认出是哪家企业、谁，所有人会共用一个计数；这里让认身份的先跑（S06-7）
        $middleware->prependToPriorityList(\Illuminate\Routing\Middleware\ThrottleRequests::class, RequireGatewayContext::class);
        $middleware->alias([
            'gateway.context' => RequireGatewayContext::class,
            'actor' => ResolveActor::class,
            'billing.feature' => \App\Http\Middleware\RequireBillingFeature::class,
            'platform.admin' => \App\Http\Middleware\RequirePlatformAdmin::class, // 平台后台 X5：/survey/admin/*
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (ValidationException $e, Request $request) {
            return response()->json([
                'code' => 'VALIDATION_FAILED',
                'message' => $e->validator->errors()->first() ?: '参数有误',
                'errors' => $e->errors(),
            ], 422);
        });
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            $status = $e->getStatusCode();
            $message = $e->getMessage();
            if ($message === '') {
                $message = match ($status) {
                    404 => '资源不存在',
                    403 => '没有权限',
                    401 => '未登录',
                    429 => '操作太频繁，请稍后再试',
                    default => '请求失败',
                };
            }

            return response()->json(['code' => 'HTTP_'.$status, 'message' => $message], $status);
        });
    })->create();
