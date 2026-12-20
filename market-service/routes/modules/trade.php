<?php

/* MA · Trade 路由：确认订单、下单、订单、采购申请、采购清单（开关 cart）；伙伴销售；平台订单；billing 回调（专用口令） */

use App\Modules\Trade\Http\Controllers\AdminOrderController as A;
use App\Modules\Trade\Http\Controllers\InternalController as I;
use App\Modules\Trade\Http\Controllers\OrderController as O;
use App\Modules\Trade\Http\Controllers\PartnerSalesController as P;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market')->middleware('market.web')->group(function () {
    Route::post('checkout', [O::class, 'quote']);
    Route::post('orders', [O::class, 'submit']);
    Route::get('orders', [O::class, 'index']);
    Route::get('orders/{no}', [O::class, 'show'])->where('no', '[A-Z0-9]+');
    Route::post('orders/{no}/cancel', [O::class, 'cancel'])->where('no', '[A-Z0-9]+');
    Route::post('orders/{no}/pay', [O::class, 'pay'])->where('no', '[A-Z0-9]+');
    Route::post('orders/{no}/lines/{lineNo}/retry-install', [O::class, 'retryInstall'])->where('no', '[A-Z0-9]+')->whereNumber('lineNo');

    Route::get('purchase-requests', [O::class, 'prIndex']);
    Route::post('purchase-requests', [O::class, 'prStore']);
    Route::post('purchase-requests/{id}/{act}', [O::class, 'prAct'])->whereNumber('id')->whereIn('act', ['cancel', 'reject', 'checkout']);

    Route::middleware('feature:cart')->group(function () {
        Route::get('cart', [O::class, 'cartShow']);
        Route::post('cart/items', [O::class, 'cartAdd']);
        Route::put('cart/items/{id}', [O::class, 'cartUpdate'])->whereNumber('id');
        Route::delete('cart/items/{id}', [O::class, 'cartRemove'])->whereNumber('id');
        Route::post('cart/checkout', [O::class, 'cartCheckout']);
    });

    Route::get('partner/sales', [P::class, 'index']);
    Route::get('partner/sales/{no}', [P::class, 'show'])->where('no', '[A-Z0-9]+');
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('orders', [A::class, 'index']);
    Route::get('orders/{no}', [A::class, 'show'])->where('no', '[A-Z0-9]+');
    Route::post('orders/{no}/close', [A::class, 'close'])->where('no', '[A-Z0-9]+');
    Route::post('orders/{no}/lines/{lineNo}/retry-install', [A::class, 'retryInstall'])->where('no', '[A-Z0-9]+')->whereNumber('lineNo');
});

Route::prefix('v1/internal/market')->middleware(['internal.token:billing-callback', 'throttle:market-internal'])->group(function () {
    Route::post('billing-callback', [I::class, 'billingCallback']);
});
