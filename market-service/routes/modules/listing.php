<?php

/*
 * MB · Listing 路由（契约 §3）：
 *   /api/v1/market/partner/{sources, works, products, builds, versions, bundles}/**   伙伴「作品与上架」「商品管理」
 *   /api/v1/market/admin/{reviews, listing, supervision}/**                            平台审核、白名单、自营打包、处置、监管
 * 伙伴端写接口挂 feature:partner_listing（关着时写 403 FEATURE_DISABLED，读照常）。
 */

use App\Modules\Listing\Http\Controllers\AdminListingController as A;
use App\Modules\Listing\Http\Controllers\PartnerListingController as P;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market/partner')->middleware(['market.web', 'feature:partner_listing'])->group(function () {
    Route::get('overview', [P::class, 'overview']);           // MKI：伙伴概况（白名单、闸门、配额、角色、资格条件）
    Route::get('products/options', [P::class, 'productOptions']); // MKI：编辑器可选类目与标签
    Route::get('sources', [P::class, 'sources']);
    Route::get('works', [P::class, 'works']);
    Route::post('works', [P::class, 'createWork']);
    Route::get('works/{id}', [P::class, 'work'])->whereNumber('id');
    Route::post('works/{id}/consent-requests', [P::class, 'requestConsent'])->whereNumber('id');
    Route::get('products', [P::class, 'products']);
    Route::post('products', [P::class, 'createProduct']);
    Route::get('products/{id}', [P::class, 'product'])->whereNumber('id');
    Route::put('products/{id}', [P::class, 'updateProduct'])->whereNumber('id');
    Route::post('products/{id}/skus', [P::class, 'saveSku'])->whereNumber('id');
    Route::put('products/{id}/skus/{skuId}', [P::class, 'saveSku'])->whereNumber(['id', 'skuId']);
    Route::put('products/{id}/bundle-items', [P::class, 'bundleItems'])->whereNumber('id');
    Route::post('products/{id}/build', [P::class, 'build'])->whereNumber('id');
    Route::post('products/{id}/submit', [P::class, 'submit'])->whereNumber('id');
    Route::post('products/{id}/withdraw', [P::class, 'withdraw'])->whereNumber('id');
    Route::post('products/{id}/publish', [P::class, 'publish'])->whereNumber('id');
    Route::post('products/{id}/unpublish', [P::class, 'unpublish'])->whereNumber('id');
    Route::get('products/{id}/reviews', [P::class, 'reviews'])->whereNumber('id');
    Route::get('builds/{buildId}', [P::class, 'buildShow'])->whereNumber('buildId');
    Route::get('versions/{versionId}', [P::class, 'version'])->whereNumber('versionId');
    Route::post('bundles', [P::class, 'createBundle']);
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('reviews', [A::class, 'reviews']);
    Route::get('reviews/{id}', [A::class, 'review'])->whereNumber('id');
    Route::post('reviews/{id}/approve', [A::class, 'approve'])->whereNumber('id');
    Route::post('reviews/{id}/reject', [A::class, 'reject'])->whereNumber('id');
    Route::post('reviews/{id}/rerun', [A::class, 'rerun'])->whereNumber('id');
    Route::post('reviews/{id}/retry-sign', [A::class, 'retrySign'])->whereNumber('id');
    Route::post('reviews/{id}/enter-sandbox', [A::class, 'enterSandbox'])->whereNumber('id');
    Route::get('listing/whitelist', [A::class, 'whitelist']);
    Route::post('listing/whitelist', [A::class, 'addWhitelist']);
    Route::delete('listing/whitelist/{subjectId}', [A::class, 'removeWhitelist'])->whereNumber('subjectId');
    Route::get('listing/categories/{subjectId}', [A::class, 'categories'])->whereNumber('subjectId');
    Route::put('listing/categories/{subjectId}', [A::class, 'setCategories'])->whereNumber('subjectId');
    Route::get('listing/packed-systems', [A::class, 'packedSystems']);
    Route::get('listing/products/{id}/release', [A::class, 'platformRelease'])->whereNumber('id');
    Route::post('listing/products/{id}/build', [A::class, 'platformBuild'])->whereNumber('id');
    Route::post('listing/products/{id}/submit', [A::class, 'platformSubmit'])->whereNumber('id');
    Route::post('listing/security-updates', [A::class, 'securityUpdate']);
    Route::post('listing/plagiarism', [A::class, 'plagiarism']);
    Route::get('listing/cases', [A::class, 'cases']);
    Route::get('supervision/partners', [A::class, 'supervision']);
    Route::post('supervision/price-violations', [A::class, 'priceViolation']);
});
