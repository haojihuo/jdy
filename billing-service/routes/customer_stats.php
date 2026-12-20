<?php

use App\Billing\CustomerStats\RequireStatsToken;
use App\Http\Controllers\Admin\CompanyLedgerAdminController;
use App\Http\Controllers\CustomerStats\CustomerStatsController;
use Illuminate\Support\Facades\Route;

/*
 * W3 客户中心（product/22 §1 W3、admin-plan/A2 §3.5、C0 §3.8）：由 routes/api.php 末尾一行 require 进来（已在 api 组、/api 前缀下）。
 * 全部只读。
 */

// custops-service 调的内部统计（X3 / E4：独立统计口令 X-Customer-Stats-Token；口令没配一律 403）
Route::prefix('v1/internal/billing/customer-stats')->middleware([RequireStatsToken::class, 'throttle:billing-internal'])->group(function (): void {
    Route::get('/', [CustomerStatsController::class, 'batch']);
    Route::get('/{cid}/inventory', [CustomerStatsController::class, 'inventory'])->where('cid', '[0-9]{1,18}');
});

// 平台端「客户详情 → 套餐与账单」：订单、钱包流水（网关口令 + X-Platform-Admin: 1，与 /billing/admin/* 其余接口同一套中间件）
Route::prefix('v1/billing/admin/companies/{id}')->middleware(['billing.gateway', 'throttle:billing-api', 'billing.platform'])
    ->where(['id' => '[0-9]{1,18}'])->group(function (): void {
        Route::get('/orders', [CompanyLedgerAdminController::class, 'orders']);
        Route::get('/ledger', [CompanyLedgerAdminController::class, 'ledger']);
    });
