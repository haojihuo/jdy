<?php

/* MS2 · Quote 路由：买家询价 / 接受报价、伙伴报价、平台报价（自营）与查看。feature:quote 只拦写 */

use App\Modules\Quote\Http\Controllers\QuoteController as Q;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market')->middleware(['market.web', 'feature:quote'])->group(function () {
    Route::get('quotes', [Q::class, 'index']);
    Route::post('quotes', [Q::class, 'store']);
    Route::get('quotes/{no}', [Q::class, 'show']);
    Route::post('quotes/{no}/{act}', [Q::class, 'buyerAct'])->whereIn('act', ['accept', 'decline', 'close']);

    Route::get('partner/quotes', [Q::class, 'partnerIndex']);
    Route::get('partner/quotes/{no}', [Q::class, 'partnerShow']);
    Route::post('partner/quotes/{no}/quote', [Q::class, 'partnerQuote']);
    Route::post('partner/quotes/{no}/{act}', [Q::class, 'partnerAct'])->whereIn('act', ['withdraw', 'decline']);
});

Route::prefix('v1/market/admin')->middleware(['market.admin', 'feature:quote'])->group(function () {
    Route::get('quotes', [Q::class, 'adminIndex']);
    Route::get('quotes/{no}', [Q::class, 'adminShow']);
    Route::post('quotes/{no}/quote', [Q::class, 'adminQuote']);
    Route::post('quotes/{no}/{act}', [Q::class, 'adminAct'])->whereIn('act', ['withdraw', 'decline', 'close']);
});
