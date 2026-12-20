<?php

/* MA · Catalog 路由：企业端详情 / 预检 / 字段匹配 / 作品同意；平台端类目、税目、商品（自营）、强制下架与召回（双人） */

use App\Modules\Catalog\Http\Controllers\AdminCatalogController as A;
use App\Modules\Catalog\Http\Controllers\CatalogController as C;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market')->middleware('market.web')->group(function () {
    Route::get('products/{code}', [C::class, 'show'])->where('code', '[A-Za-z0-9._-]+');
    Route::post('products/{code}/precheck', [C::class, 'precheck'])->where('code', '[A-Za-z0-9._-]+');
    Route::post('products/{code}/field-match', [C::class, 'fieldMatch'])->where('code', '[A-Za-z0-9._-]+');
    Route::get('work-consents/{workId}', [C::class, 'workConsent'])->whereNumber('workId');
    Route::post('work-consents/{workId}', [C::class, 'decideWorkConsent'])->whereNumber('workId');
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('categories', [A::class, 'categories']);
    Route::post('categories', [A::class, 'saveCategory']);
    Route::put('categories/{id}', [A::class, 'saveCategory'])->whereNumber('id');
    Route::get('categories/tags', [A::class, 'tags']);
    Route::post('categories/tags', [A::class, 'saveTag']);
    Route::get('categories/tax-codes', [A::class, 'taxCodes']);
    Route::post('categories/tax-codes', [A::class, 'saveTaxCode']);

    Route::get('products', [A::class, 'products']);
    Route::post('products', [A::class, 'createProduct']);
    Route::get('products/{id}', [A::class, 'product'])->whereNumber('id');
    Route::put('products/{id}', [A::class, 'updateProduct'])->whereNumber('id');
    Route::post('products/{id}/skus', [A::class, 'saveSku'])->whereNumber('id');
    Route::put('products/{id}/skus/{skuId}', [A::class, 'saveSku'])->whereNumber(['id', 'skuId']);
    Route::put('products/{id}/bundle-items', [A::class, 'saveBundleItems'])->whereNumber('id');
    Route::post('products/{id}/bundle-check', [A::class, 'bundleCheck'])->whereNumber('id');
    Route::post('products/{id}/versions', [A::class, 'createVersion'])->whereNumber('id');
    Route::post('products/{id}/versions/{vid}/status', [A::class, 'versionStatus'])->whereNumber(['id', 'vid']);
    Route::post('products/{id}/status', [A::class, 'status'])->whereNumber('id');
    Route::post('products/{id}/force-delist', [A::class, 'forceDelist'])->whereNumber('id');
    Route::post('products/{id}/recall', [A::class, 'recall'])->whereNumber('id');
});
