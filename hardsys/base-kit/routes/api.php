<?php

use App\Http\Controllers\Hs\HealthController;
use App\Http\Controllers\Hs\MeController;
use Illuminate\Support\Facades\Route;

/*
 * base-kit 路由骨架（ai-locked）。业务路由写在 routes/business.php，自动套在 /api 下并要求身份。
 */
Route::get('/healthz', [HealthController::class, 'healthz']);
Route::get('/readyz', [HealthController::class, 'readyz']);

Route::prefix('api')->middleware('hs.identity')->group(function (): void {
    Route::get('/me', [MeController::class, 'me']);
    Route::get('/platform/users', [MeController::class, 'users']);
    Route::get('/platform/depts', [MeController::class, 'depts']);

    if (is_file(base_path('routes/business.php'))) {
        require base_path('routes/business.php');
    }
});

// 前端单页：除 /api /healthz /readyz 之外都回 index.html（静态资源由 server.php / 网关在前面处理）
Route::fallback(function () {
    $index = public_path((string) config('hs.web_index'));
    if (request()->is('api/*') || ! is_file($index)) {
        return response()->json(['code' => 'HS_HTTP_404', 'message' => '接口不存在'], 404);
    }

    return response((string) file_get_contents($index), 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
});
