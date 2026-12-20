<?php

/* MS2 · Promotion 路由：伙伴买推广位（feature:paid_promotion 只拦写）、平台审核 / 驳回退款（双人） / 改位置 */

use App\Modules\Promotion\Http\Controllers\PromotionController as P;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market/partner')->middleware(['market.web', 'feature:paid_promotion'])->group(function () {
    Route::get('promotions/slots', [P::class, 'slots']);
    Route::get('promotions', [P::class, 'index']);
    Route::post('promotions', [P::class, 'store']);
    Route::get('promotions/{no}', [P::class, 'show']);
});
// 收尾动作（取消未付、付完查单）不受开关影响
Route::prefix('v1/market/partner')->middleware('market.web')->group(function () {
    Route::post('promotions/{no}/cancel', [P::class, 'cancel']);
    Route::post('promotions/{no}/refresh', [P::class, 'refresh']);
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('promotions', [P::class, 'adminIndex']);
    Route::get('promotions/{no}', [P::class, 'adminShow']);
    Route::post('promotions/{no}/approve', [P::class, 'approve']);
    Route::post('promotions/{no}/reject', [P::class, 'reject']);
    Route::put('promotions/slots/{id}', [P::class, 'updateSlot'])->whereNumber('id');
});
