<?php

use App\Http\Controllers\Admin\CostAdminController;
use App\Http\Middleware\RequireCostViewer;
use Illuminate\Support\Facades\Route;

/*
 * 成本核算器（product/billing-handoff/CC-成本核算器.md）：由 routes/api.php 末尾一行 require 进来（已在 api 组、/api 前缀下）。
 *   /api/v1/billing/admin/cost/*          平台端，只有平台企业的超级管理员（网关口令 + X-Platform-Admin: 1 + 超管）
 *   /api/v1/internal/billing/cost-events  各服务给没有计量的成本补埋点（内部口令）
 */
Route::prefix('v1/billing/admin/cost')->middleware(['billing.gateway', 'throttle:billing-api', 'billing.platform', RequireCostViewer::class])->group(function (): void {
    Route::get('/overview', [CostAdminController::class, 'overview']);
    Route::get('/companies', [CostAdminController::class, 'companies']);
    Route::get('/companies/{id}', [CostAdminController::class, 'company'])->where('id', '[0-9]{1,18}');
    Route::get('/actions', [CostAdminController::class, 'actions']);
    Route::get('/models', [CostAdminController::class, 'models']);
    Route::get('/services', [CostAdminController::class, 'services']);
    Route::get('/plans', [CostAdminController::class, 'plans']);
    Route::get('/sources', [CostAdminController::class, 'sources']);
    Route::get('/rates', [CostAdminController::class, 'rates']);
    Route::post('/rates', [CostAdminController::class, 'saveRate']);
    Route::post('/rates/preview', [CostAdminController::class, 'previewRate']);
    Route::get('/price-table', [CostAdminController::class, 'priceTable']);
    Route::put('/price-table/{key}', [CostAdminController::class, 'savePrice'])->where('key', '[a-z0-9_]{1,48}');
    Route::get('/allocation', [CostAdminController::class, 'allocation']);
    Route::put('/allocation', [CostAdminController::class, 'saveAllocation']);
    Route::get('/settings', [CostAdminController::class, 'settings']);
    Route::put('/settings', [CostAdminController::class, 'saveSettings']);
    Route::get('/alerts', [CostAdminController::class, 'alerts']);
    Route::post('/alerts/{id}/done', [CostAdminController::class, 'doneAlert'])->whereNumber('id');
    Route::get('/reports', [CostAdminController::class, 'reports']);
    Route::get('/export', [CostAdminController::class, 'export']);
    Route::post('/sync', [CostAdminController::class, 'sync']);
});

// 埋点上报：专用口令（每个服务一把，见 RequireCostEventToken），不走公共内部口令
Route::prefix('v1/internal/billing')->middleware([\App\Http\Middleware\RequireCostEventToken::class, 'throttle:billing-internal'])->group(function (): void {
    Route::post('/cost-events', [CostAdminController::class, 'ingestEvent']);
});
