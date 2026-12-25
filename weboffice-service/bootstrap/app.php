<?php

use App\Http\Middleware\RequireGatewayContext;
use App\Http\Middleware\ResolveWebOfficeToken;
use App\Http\Middleware\VerifyWpsSignature;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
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
        then: function (): void {
            // WPS 回调 + 签名直链：无前缀、无 session / CSRF（纯机器对机器）
            Route::group([], base_path('routes/callback.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // 回调与直链都是机器对机器，不需要 CSRF / session；api 组默认就是无状态的
        $middleware->alias([
            'wps.signature' => VerifyWpsSignature::class,
            'wps.token' => ResolveWebOfficeToken::class,
            'gateway.context' => RequireGatewayContext::class,
            'billing.feature' => \App\Http\Middleware\RequireBillingFeature::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // WPS 回调约定：出错也回 JSON，code 非 0；HTTP 状态保持原样便于排查
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($request->is('v3/*') || $request->is('files/*')) {
                return response()->json([
                    'code' => $e->getStatusCode(),
                    'message' => $e->getMessage() ?: 'error',
                ], $e->getStatusCode());
            }

            return null;
        });
    })->create();
