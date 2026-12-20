<?php

/*
 * 官网 Q4 · 商品分销路由（由 DistributionServiceProvider 以 /api 前缀 + api 组加载；接口说明见 product/site-handoff/Q4-分销接口.md §4.1）。
 */

use App\Modules\Distribution\Http\Controllers\AdminController as A;
use App\Modules\Distribution\Http\Controllers\BuyerController as B;
use App\Modules\Distribution\Http\Controllers\PartnerController as P;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market/partner/distribution')->middleware('market.web')->group(function () {
    Route::get('settings', [P::class, 'settings']);
    Route::put('settings/{productId}', [P::class, 'updateSetting'])->whereNumber('productId');
    Route::get('catalog', [P::class, 'catalog']);
    Route::get('links', [P::class, 'links']);
    Route::post('links', [P::class, 'createLink']);
    Route::get('orders', [P::class, 'orders']);
    Route::get('stats', [P::class, 'stats']);
});

Route::prefix('v1/market/distribution')->middleware('market.web')->group(function () {
    Route::get('land', [B::class, 'land']);
    Route::post('touch', [B::class, 'touch']);
});

// 未登录落地：只发签名令牌 + 记点击，不记归因（登录后 touch）
Route::prefix('v1/market/public/distribution')->middleware(\App\Modules\Distribution\Http\Middleware\GatewayOnly::class)->group(function () {
    Route::get('land', [B::class, 'landPublic']);
});

Route::prefix('v1/market/admin/distribution')->middleware('market.admin')->group(function () {
    Route::get('report', [A::class, 'report']);
    Route::get('lines', [A::class, 'lines']);
    Route::post('links/{id}/disable', [A::class, 'disable'])->whereNumber('id');
});
