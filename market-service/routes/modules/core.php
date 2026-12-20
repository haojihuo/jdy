<?php

/*
 * MA · Core 路由（契约 §3）：内部 menu-context / partner-events / partner-products/count；平台端双人审核队列。
 * routes/api.php 由 Laravel 自动加 /api 前缀，这里从 v1 写起。
 */

use App\Modules\Core\Http\Controllers\DualReviewController as D;
use App\Modules\Core\Http\Controllers\InternalController as I;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/internal/market')->middleware('market.internal')->group(function () {
    Route::get('menu-context', [I::class, 'menuContext']);
    Route::post('partner-events', [I::class, 'partnerEvents']);
    Route::get('partner-products/count', [I::class, 'partnerProductsCount']);
});

Route::prefix('v1/market/admin/dual-reviews')->middleware('market.admin')->group(function () {
    Route::get('/', [D::class, 'index']);
    Route::post('{id}/approve', [D::class, 'approve'])->whereNumber('id');
    Route::post('{id}/reject', [D::class, 'reject'])->whereNumber('id');
});
