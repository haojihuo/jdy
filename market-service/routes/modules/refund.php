<?php

/* 退款规则（契约 69）：企业端看能不能退、规则原文；平台端管开关、特批、卸载进度 */

use App\Modules\Refund\Http\Controllers\RefundController as C;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market')->middleware('market.web')->group(function () {
    Route::get('orders/{no}/refund-policy', [C::class, 'policy'])->where('no', '[A-Za-z0-9-]+');
    Route::get('refund-terms', [C::class, 'terms']);
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('refund-switches', [C::class, 'switches']);
    Route::post('refund-switches', [C::class, 'setSwitch']);
    Route::get('special-refunds', [C::class, 'specials']);
    Route::get('special-refunds/summary', [C::class, 'summary']);
    Route::get('special-refunds/{id}', [C::class, 'special'])->whereNumber('id');
    Route::post('special-refunds', [C::class, 'createSpecial']);
    Route::post('special-refunds/{id}/withdraw', [C::class, 'withdrawSpecial'])->whereNumber('id');
    Route::post('refunds/notes', [C::class, 'notes']);
    Route::get('refunds/{id}/prep', [C::class, 'prep'])->whereNumber('id');
    Route::post('refunds/{id}/clean-retry', [C::class, 'cleanRetry'])->whereNumber('id');
});
