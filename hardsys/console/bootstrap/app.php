<?php

use App\Billing\QuotaDenied;
use App\Http\Middleware\PlatformContext;
use App\Http\Middleware\QuotaGate;
use App\Http\Middleware\RequireCompanyAdmin;
use App\Http\Middleware\ServiceAccountAuth;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            // 网关路由（auth_request / enter / logout / 沙箱内部 SDK）：不走 web 组——不要 session、CSRF、cookie 加密，
            // cookie 原样读写，nginx 子请求能直接校验。
            Route::middleware([])->group(base_path('routes/gateway.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'hs.platform' => PlatformContext::class,
            'hs.admin' => RequireCompanyAdmin::class,
            'hs.quota' => QuotaGate::class,
            'hs.service' => ServiceAccountAuth::class,
        ]);
        // 全部是机器 / 网关对接：api 组不限流（平台网关已限），也不需要 session
        $middleware->api(remove: [ThrottleRequests::class.':api']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // 模型出口的兜底判额（LlmGateway → QuotaClient::guardCall）在控制器里没被接住时，仍按和 QuotaGate 一样的错误体返回，不变成 500
        $exceptions->render(fn (QuotaDenied $e) => response()->json($e->toResponse(), $e->status));
    })->create();
