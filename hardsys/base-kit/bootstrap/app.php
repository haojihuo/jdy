<?php

use App\Exceptions\HsExceptionRenderer;
use App\Hs\Middleware\Idempotent;
use App\Hs\Middleware\RequirePermission;
use App\Hs\Middleware\SecurityHeaders;
use App\Hs\Middleware\VerifyHsIdentity;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

/*
 * 写死系统 base-kit 启动文件（ai-locked：业务代码不许改）。
 *  - 没有 web 组：无 session / CSRF / cookie 加密。身份只来自网关签名头。
 *  - api 组 = 安全头 + 身份校验；/healthz /readyz 在 routes/api.php 里显式豁免。
 */
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(prepend: [SecurityHeaders::class]);
        $middleware->api(remove: [\Illuminate\Routing\Middleware\ThrottleRequests::class.':api']);
        $middleware->alias([
            'hs.identity' => VerifyHsIdentity::class,
            'hs.can' => RequirePermission::class,
            'hs.idempotent' => Idempotent::class,
        ]);
        $middleware->trustProxies(at: '127.0.0.1');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        HsExceptionRenderer::register($exceptions);
    })->create();
