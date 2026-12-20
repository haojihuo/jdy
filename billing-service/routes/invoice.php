<?php

use App\Http\Controllers\Admin\InvoiceAdminController;
use App\Http\Controllers\InvoiceController;
use App\Http\Middleware\RequireInvoicePlatform;
use Illuminate\Support\Facades\Route;

/*
 * 开票（H5 2026-12-20，规则都在平台开票配置里）：由 routes/api.php 末尾一行 require 进来（已在 api 组、/api 前缀下）。
 *   /api/v1/billing/invoice/*         企业端（费用中心 → 发票）：企业超管或财务管理员（billing.finance）
 *   /api/v1/billing/admin/invoice/*   平台端（平台管理 → 财务审核 → 开票）：平台企业的超管或开票审核人；改配置只有平台超管
 */
Route::prefix('v1/billing/invoice')->middleware(['billing.gateway', 'throttle:billing-api', 'billing.finance'])->group(function (): void {
    Route::get('/summary', [InvoiceController::class, 'summary']);
    Route::get('/sources', [InvoiceController::class, 'sources']);
    Route::get('/titles', [InvoiceController::class, 'titles']);
    Route::post('/titles', [InvoiceController::class, 'storeTitle']);
    Route::put('/titles/{id}', [InvoiceController::class, 'updateTitle'])->whereNumber('id');
    Route::delete('/titles/{id}', [InvoiceController::class, 'deleteTitle'])->whereNumber('id');
    Route::post('/titles/{id}/default', [InvoiceController::class, 'defaultTitle'])->whereNumber('id');
    Route::get('/applications', [InvoiceController::class, 'applications']);
    Route::post('/applications', [InvoiceController::class, 'apply']);
    Route::get('/applications/{id}', [InvoiceController::class, 'show'])->whereNumber('id');
    Route::post('/applications/{id}/withdraw', [InvoiceController::class, 'withdraw'])->whereNumber('id');
    Route::get('/invoices/{id}/file/{kind}', [InvoiceController::class, 'file'])->whereNumber('id')->where('kind', 'pdf|xml');
});

Route::prefix('v1/billing/admin/invoice')->middleware(['billing.gateway', 'throttle:billing-api', 'billing.platform'])->group(function (): void {
    Route::middleware(RequireInvoicePlatform::class.':review')->group(function (): void {
        Route::get('/settings', [InvoiceAdminController::class, 'settings']);
        Route::get('/counts', [InvoiceAdminController::class, 'counts']);
        Route::get('/applications', [InvoiceAdminController::class, 'applications']);
        Route::get('/applications/{id}', [InvoiceAdminController::class, 'show'])->whereNumber('id');
        Route::post('/applications/{id}/approve', [InvoiceAdminController::class, 'approve'])->whereNumber('id');
        Route::post('/applications/{id}/reject', [InvoiceAdminController::class, 'reject'])->whereNumber('id');
        Route::post('/applications/{id}/issue', [InvoiceAdminController::class, 'issue'])->whereNumber('id');
        Route::post('/invoices/{id}/red', [InvoiceAdminController::class, 'red'])->whereNumber('id');
        Route::get('/invoices/{id}/file/{kind}', [InvoiceAdminController::class, 'file'])->whereNumber('id')->where('kind', 'pdf|xml');
    });
    Route::put('/settings', [InvoiceAdminController::class, 'saveSettings'])->middleware(RequireInvoicePlatform::class.':config');
});
