<?php

/* MA · AfterSale 路由：企业端售后（财务）、伙伴端售后、平台端售后 / 介入 / 先行赔付（双人） */

use App\Modules\AfterSale\Http\Controllers\AfterSaleController as S;
use App\Modules\AfterSale\Http\Controllers\RefundVerifyController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market')->middleware('market.web')->group(function () {
    Route::get('after-sales', [S::class, 'index']);
    Route::post('after-sales', [S::class, 'store']);
    Route::get('after-sales/{id}', [S::class, 'show'])->whereNumber('id');
    Route::post('after-sales/{id}/{act}', [S::class, 'buyerAct'])->whereNumber('id')->whereIn('act', ['confirm-fixed', 'not-fixed', 'escalate', 'cancel']);

    Route::get('partner/after-sales', [S::class, 'partnerIndex']);
    Route::get('partner/after-sales/{id}', [S::class, 'partnerShow'])->whereNumber('id');
    Route::post('partner/after-sales/{id}/{act}', [S::class, 'partnerAct'])->whereNumber('id')->whereIn('act', ['agree', 'repair', 'reject']);
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('after-sales', [S::class, 'adminIndex']);
    Route::get('after-sales/{id}', [S::class, 'adminShow'])->whereNumber('id');
    Route::post('after-sales/{id}/{act}', [S::class, 'adminAct'])->whereNumber('id')->whereIn('act', ['arbitrate', 'retry', 'agree', 'repair', 'reject']);
    Route::get('compensations', [S::class, 'compensations']);
    Route::post('compensations', [S::class, 'createCompensation']);
});

// billing 批准退款时、打款前来核对（只认 billing → market 专用口令）
Route::prefix('v1/internal/market')->middleware(['internal.token:billing-callback', 'throttle:market-internal'])->group(function () {
    Route::post('refunds/verify', RefundVerifyController::class);
});
