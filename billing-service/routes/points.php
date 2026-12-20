<?php

use App\Http\Controllers\Admin\PointsAdminController;
use App\Http\Controllers\PointsController;
use App\Http\Controllers\PointsInternalController;
use Illuminate\Support\Facades\Route;

/*
 * 统一点数（product/44；交接单 product/billing-handoff/PT-统一点数.md）。由 AppServiceProvider 挂在 /api 下（不改 routes/api.php）。
 *   /api/v1/internal/billing/points/*   各服务按动作冻结 / 结算 / 退回；成本核算器读流水、回填成本
 *   /api/v1/billing/points/*            企业端（网关转发）
 *   /api/v1/billing/admin/points/*      平台端
 */
// 只认公共内部口令（各自研服务）；partner / market 专用口令进不来（复测 L1）
Route::prefix('v1/internal/billing/points')->middleware(['billing.internal', 'billing.caller:shared', 'throttle:billing-internal'])->group(function (): void {
    Route::post('/hold', [PointsInternalController::class, 'hold']);
    Route::post('/settle', [PointsInternalController::class, 'settle']);
    Route::post('/cancel', [PointsInternalController::class, 'cancel']);
    Route::post('/quote', [PointsInternalController::class, 'quote']);
    Route::get('/prices', [PointsInternalController::class, 'prices']);
});

// 成本核算器：单独的口令（BILLING_COST_TOKEN，请求头 X-Billing-Cost-Token），不收公共内部口令
Route::prefix('v1/internal/billing/points')->middleware([\App\Http\Middleware\RequireCostToken::class, 'throttle:billing-internal'])->group(function (): void {
    Route::get('/feed', [PointsInternalController::class, 'feed']);
    Route::post('/costs', [PointsInternalController::class, 'cost']);
});

Route::prefix('v1/billing/points')->middleware(['billing.gateway', 'throttle:billing-api'])->group(function (): void {
    Route::get('/overview', [PointsController::class, 'overview']);
    Route::get('/prices', [PointsController::class, 'prices']);
    Route::get('/events', [PointsController::class, 'events']);
    Route::get('/events/export', [PointsController::class, 'export']);
    Route::post('/quote', [PointsController::class, 'quote']);
    Route::put('/settings', [PointsController::class, 'settings'])->middleware('billing.finance:super');
    Route::middleware('billing.finance')->group(function (): void {
        Route::get('/proxy-orders', [PointsController::class, 'proxyOrders']);
        Route::post('/proxy-orders', [PointsController::class, 'proxyOrder']);
    });
});

Route::prefix('v1/billing/admin/points')->middleware(['billing.gateway', 'throttle:billing-api', 'billing.platform'])->group(function (): void {
    Route::get('/prices', [PointsAdminController::class, 'prices']);
    Route::post('/prices', [PointsAdminController::class, 'schedulePrice']);
    Route::post('/prices/{id}/cancel', [PointsAdminController::class, 'cancelPrice'])->whereNumber('id');
    Route::get('/monthly', [PointsAdminController::class, 'monthly']);
    Route::put('/monthly', [PointsAdminController::class, 'updateMonthly']);
    Route::get('/packs', [PointsAdminController::class, 'packs']);
    Route::put('/packs', [PointsAdminController::class, 'updatePacks']);
    Route::get('/report', [PointsAdminController::class, 'report']);
});
