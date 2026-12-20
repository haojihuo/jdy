<?php

/* MA · Promo 路由：平台活动（限时折扣 / 组合活动 ← flash_sale；券 / 满减 / 加价购 ← coupon）；企业端领券（coupon） */

use App\Modules\Promo\Http\Controllers\PromoController as P;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market/admin/promo')->middleware('market.admin')->group(function () {
    Route::get('campaigns', [P::class, 'index']);
    Route::post('campaigns', [P::class, 'store']);
    Route::get('campaigns/{id}', [P::class, 'show'])->whereNumber('id');
    Route::put('campaigns/{id}', [P::class, 'update'])->whereNumber('id');
    Route::post('campaigns/{id}/{to}', [P::class, 'status'])->whereNumber('id')->whereIn('to', ['activate', 'end', 'cancel']);
});

Route::prefix('v1/market/coupons')->middleware(['market.web', 'feature:coupon'])->group(function () {
    Route::get('available', [P::class, 'available']);
    Route::post('campaigns/{id}/claim', [P::class, 'claim'])->whereNumber('id');
    Route::get('mine', [P::class, 'mine']);
});
