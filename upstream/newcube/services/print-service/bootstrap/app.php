<?php

use App\Domain\PrintTemplate\Exceptions\InvalidTemplateDataException;
use App\Domain\PrintTemplate\Exceptions\PrintTemplateNotFoundException;
use App\Domain\PrintTemplate\Exceptions\TenantStorageUnavailableException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

// jdy2-xh: internal guard —— 内部口令检查的共用包（XH）。放在这里而不是 providers.php：开了配置缓存时那个文件不执行。包不在就跳过，服务照常启动
if (is_file($guard = dirname(__DIR__, 4).'/packages/jdy-internal-guard/load.php')) {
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
        $middleware->append(\Newcube\Nacos\Http\Middleware\SetLocaleFromAcceptLanguage::class);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (PrintTemplateNotFoundException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $e->getMessage()], 404);
            }
        });

        $exceptions->render(function (InvalidTemplateDataException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        });

        $exceptions->render(function (TenantStorageUnavailableException $e, Request $request) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $e->getMessage()], 503);
            }
        });
    })->create();
