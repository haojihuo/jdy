<?php

use App\Http\Middleware\RequireInstallerToken;
use App\Support\InstallerException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

// 内部口令检查的共用包（XH）。放在这里而不是 providers.php：开了配置缓存时那个文件不执行。包不在就跳过，服务照常启动
if (is_file($guard = dirname(__DIR__, 2).'/packages/jdy-internal-guard/load.php')) {
    require_once $guard;
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // W1 给应用市场（MI）留的自动发现：routes/market.php 存在就按 api 组加载（前缀 /api，与 routes/api.php 同）；不存在时无影响
        then: function () {
            if (is_file(base_path('routes/market.php'))) {
                \Illuminate\Support\Facades\Route::middleware('api')->prefix('api')->group(base_path('routes/market.php'));
            }
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(at: ['127.0.0.1', '::1']);
        $middleware->alias(['installer.token' => RequireInstallerToken::class]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // 统一返回 {code, message, data}（契约 §2）
        $exceptions->render(fn (InstallerException $e) => response()->json(['code' => $e->errorCode, 'message' => $e->getMessage(), 'data' => $e->data], $e->status, [], JSON_UNESCAPED_UNICODE));
        $exceptions->render(fn (ValidationException $e) => response()->json(['code' => 'VALIDATION_FAILED', 'message' => '请求参数不对', 'data' => ['errors' => $e->errors()]], 422, [], JSON_UNESCAPED_UNICODE));
        $exceptions->render(function (HttpExceptionInterface $e) {
            $s = $e->getStatusCode();

            return response()->json(['code' => $s === 404 ? 'NOT_FOUND' : 'HTTP_'.$s, 'message' => $s === 404 ? '资源不存在' : '请求失败', 'data' => null], $s, [], JSON_UNESCAPED_UNICODE);
        });
        $exceptions->render(function (Throwable $e, Request $request) {
            if (config('app.debug') || ! $request->is('api/*')) {
                return null;
            }

            return response()->json(['code' => 'INTERNAL_ERROR', 'message' => '服务内部错误', 'data' => null], 500, [], JSON_UNESCAPED_UNICODE);
        });
    })->create();
