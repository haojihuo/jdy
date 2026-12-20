<?php

/*
 * MB · MarketListing 路由（契约 §3：/api/v1/internal/partner/market/**，只给 market-service 调，网关不转发）。
 *   P1 seller-context、P2 pricing-context、P3 listing-quota、P4 works（作品与客户同意）、主营类目白名单。
 * 企业端客户同意走 market 代理（market 从网关可信头带 company_id / user_id）。
 */

use App\Modules\MarketListing\Http\Controllers\MarketInternalController as M;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/internal/partner/market')->middleware('partner.internal')->group(function () {
    Route::get('seller-context', [M::class, 'sellerContext']);
    Route::get('pricing-context', [M::class, 'pricingContext']);
    Route::post('listing-quota/{op}', [M::class, 'quota'])->whereIn('op', ['acquire', 'release']);
    Route::get('category-whitelist', [M::class, 'categories']);
    Route::put('category-whitelist', [M::class, 'setCategories']);
    Route::get('works', [M::class, 'works']);
    Route::post('works', [M::class, 'createWork']);
    Route::get('works/{id}', [M::class, 'work'])->whereNumber('id');
    Route::put('works/{id}/package', [M::class, 'workPackage'])->whereNumber('id');
    Route::post('works/{id}/consent-requests', [M::class, 'consentRequest'])->whereNumber('id');
    Route::post('works/{id}/consents', [M::class, 'consent'])->whereNumber('id');
    Route::get('works/{id}/verify', [M::class, 'verifyWork'])->whereNumber('id');
});
