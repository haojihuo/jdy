<?php

use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use App\Http\Middleware\EnforceCompanySubscriptionWriteGuard;
use App\Http\Middleware\EnsureCompanyActive;
use App\Http\Middleware\EnsureTenantDatabaseReady;
use App\Http\Middleware\MockDesignerAuth;
use App\Http\Middleware\ResolveCompanyContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(\App\Http\Middleware\SetLocaleFromAcceptLanguage::class);
        // jdy2-audit: Z-053 trust proxies —— 只信任本机反代（nginx → 127.0.0.1:8081），否则 $request->ip() 恒为 127.0.0.1
        $middleware->trustProxies(at: array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('JDY2_GW_TRUSTED_PROXIES', '127.0.0.1,::1'))
        ))));
        // 注册租户分库中间件别名，便于在 routes/api.php 按路由组精确挂载。
        $middleware->alias([
            'resolve.company.context' => ResolveCompanyContext::class,
            'ensure.tenant.db.ready' => EnsureTenantDatabaseReady::class,
            'mock.designer.auth' => MockDesignerAuth::class,
            'users.service.token.auth' => AuthenticateWithUsersServiceToken::class,
            // jdy2-billing: D alias tripwire —— BillingBridgeServiceProvider 的 /api/v1/billing/* 用这个别名鉴权；改名要同步 overlay
            'subscription.write.guard' => EnforceCompanySubscriptionWriteGuard::class,
            'ensure.company.active' => EnsureCompanyActive::class,
            // jdy2-partner: I alias tripwire —— PartnerBridgeServiceProvider 的 /api/v1/partner/* 挂这个别名；改名要同步 overlay
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        \App\Support\Jdy2\UpstreamDown::register($exceptions); // jdy2: 上游连不上、超时统一给中文提示
    })->create();
