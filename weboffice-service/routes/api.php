<?php

use App\Http\Controllers\DocumentController;
use Illuminate\Support\Facades\Route;

/*
 * 业务接口：经网关 /api/v1/weboffice/** 透传到这里（自动带 /api 前缀），带租户上下文。
 * WPS 回调与签名直链在 routes/callback.php（无 /api 前缀、无 session）。
 */
// 限流按「企业 + 用户」（见 AppServiceProvider）：登记和签 token 会落盘 / 插行，用更紧的一档
Route::middleware(['gateway.context', 'throttle:weboffice-read'])->prefix('v1/weboffice')->group(function (): void {
    Route::get('/config', [DocumentController::class, 'config']);
    Route::get('/documents', [DocumentController::class, 'index']);
    Route::get('/documents/{file_id}', [DocumentController::class, 'show']);
    Route::get('/documents/{file_id}/download', [DocumentController::class, 'download']);
    Route::delete('/documents/{file_id}', [DocumentController::class, 'destroy']);

    Route::get('/documents/{file_id}/grants', [DocumentController::class, 'grants']);
    Route::put('/documents/{file_id}/grants', [DocumentController::class, 'putGrant']);
    Route::delete('/documents/{file_id}/grants/{user_id}', [DocumentController::class, 'dropGrant'])->whereNumber('user_id');

    // 登记、签打开用的 token 过套餐功能开关 f_weboffice（列表、下载、删除不拦）
    Route::middleware(['throttle:weboffice-write', 'billing.feature:f_weboffice'])->group(function (): void {
        Route::post('/documents', [DocumentController::class, 'store']);
        Route::post('/documents/{file_id}/token', [DocumentController::class, 'token']);
    });
});

require __DIR__.'/customer_stats.php'; // W3（契约 22）：客户中心统计内部口（custops 调）
