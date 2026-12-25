<?php

use App\Market\Http\MarketController;
use Illuminate\Support\Facades\Route;

/*
 * 应用市场 → installer（MI，契约 15 §5.3）。W1 的 bootstrap/app.php 自动按 api 组加载本文件（前缀 /api）。
 * 只给 market-service 调（网关不转发 /api/v1/internal/**）；口令头 X-Installer-Internal-Token = INSTALLER_MARKET_TOKEN。
 */
Route::prefix('v1/internal/installer/market')->middleware('installer.market_token')->group(function () {
    Route::post('tasks', [MarketController::class, 'store']);
    Route::get('tasks', [MarketController::class, 'index']);
    Route::get('tasks/{id}', [MarketController::class, 'show'])->whereNumber('id');
    Route::post('tasks/{id}/retry', [MarketController::class, 'retry'])->whereNumber('id');
    Route::post('precheck', [MarketController::class, 'precheck']);
    Route::get('managed-systems', [MarketController::class, 'managedSystems']);
    Route::get('installations', [MarketController::class, 'installations']);
    Route::get('installations/{id}', [MarketController::class, 'installation'])->whereNumber('id');
    Route::get('installations/{id}/data-volume', [MarketController::class, 'dataVolume'])->whereNumber('id');
    Route::get('packages/{sha}/inventory', [MarketController::class, 'inventory'])->where('sha', '[0-9a-f]{64}');
    Route::get('builds/{id}/report', [MarketController::class, 'buildReport'])->whereNumber('id');
    Route::get('residuals', [MarketController::class, 'residuals']);
    Route::post('residuals/{id}/retry', [MarketController::class, 'residualRetry'])->whereNumber('id');
    Route::post('residuals/{id}/dismiss', [MarketController::class, 'residualDismiss'])->whereNumber('id');
    Route::get('exports/{taskId}', [MarketController::class, 'export'])->whereNumber('taskId');
});

// 计费权益快照问实时用量（口令在控制器里认）
Route::get('v1/internal/installer/live-usage', \App\Market\Http\LiveUsageController::class);
