<?php

use App\Http\Middleware\NoStoreHeaders;
use App\Http\Middleware\RequireInternalToken;
use App\Http\Middleware\VerifyPeerHmac;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/*
 * 本服务只监听 127.0.0.1:9216，公网经 5174 nginx 的 `location ^~ /bridge-api/ { proxy_pass http://127.0.0.1:9216/; }`
 * 进来（前缀被 nginx 去掉）。所以这里的路由不带 /api 前缀：/sso/*、/bridge/v1/*、/admin/*、/health。
 */
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        $middleware->api(append: [NoStoreHeaders::class]);
        $middleware->alias([
            'peer.hmac' => VerifyPeerHmac::class,
            'internal' => RequireInternalToken::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (ValidationException $e, Request $request) {
            return response()->json([
                'ok' => false,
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

            return response()->json(['ok' => false, 'code' => 'HTTP_'.$status, 'message' => $message], $status);
        });
    })->create();
