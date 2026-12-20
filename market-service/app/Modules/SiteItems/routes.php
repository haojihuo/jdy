<?php

/*
 * Q1 · 官网素材路由（契约 29 §1 Q1）。由 SiteItemsServiceProvider 以 api 前缀 + api 中间件组加载（同 routes/api.php 的写法，
 * 文件放在模块目录里是为了不动共享的 routes/modules）。中间件别名见 bootstrap/app.php。
 *   企业端  /api/v1/market/site-items/{code}[/shots/{n}|/preview]
 *   伙伴端  /api/v1/market/partner/site-items/**（读：partner_listing 开关；写：再加 site_items 开关）
 *   平台端  /api/v1/market/admin/reviews/{id}/site-item|site-shots/{n}、/api/v1/market/admin/listing/site-items/products/{id}/package
 *   公开    /api/v1/market/public/site-items/{code}/shots/{n}
 *   内部    /api/v1/internal/market/site-licenses、site-packages/{versionId}、site-items（Q5 浏览）、site-items/submit（Q2 提交）、site-items/kit-status
 */

use App\Modules\SiteItems\Http\Controllers\AdminSiteItemsController as A;
use App\Modules\SiteItems\Http\Controllers\InternalSiteItemsController as I;
use App\Modules\SiteItems\Http\Controllers\PartnerSiteItemsController as P;
use App\Modules\SiteItems\Http\Controllers\SiteItemsController as C;
use Illuminate\Support\Facades\Route;

$code = '[A-Za-z0-9._-]+';

Route::prefix('v1/market/site-items')->middleware('market.web')->group(function () use ($code) {
    Route::get('{code}', [C::class, 'show'])->where('code', $code);
    Route::get('{code}/shots/{n}', [C::class, 'shot'])->where('code', $code)->whereNumber('n');
    Route::get('{code}/preview', [C::class, 'preview'])->where('code', $code);
});

// 公开截图（Q5 浏览列表的 screenshots / cover；只出在售商品当前版本清单内的图片，无需登录）
Route::get('v1/market/public/site-items/{code}/shots/{n}', [C::class, 'shot'])->where('code', $code)->whereNumber('n')->middleware('throttle:240,1');

Route::prefix('v1/market/partner/site-items')->middleware(['market.web', 'feature:partner_listing'])->group(function () {
    Route::get('products/{id}/packages', [P::class, 'packages'])->whereNumber('id');
    Route::get('versions/{vid}/shots/{n}', [P::class, 'shot'])->whereNumber(['vid', 'n']);
    Route::middleware('feature:site_items')->group(function () {
        Route::post('check', [P::class, 'check']);
        Route::post('products/{id}/package', [P::class, 'upload'])->whereNumber('id');
    });
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('reviews/{id}/site-item', [A::class, 'reviewItem'])->whereNumber('id');
    Route::get('reviews/{id}/site-shots/{n}', [A::class, 'reviewShot'])->whereNumber(['id', 'n']);
    Route::post('listing/site-items/products/{id}/package', [A::class, 'platformUpload'])->whereNumber('id')->middleware('feature:site_items');
});

Route::prefix('v1/internal/market')->middleware('market.internal')->group(function () {
    Route::get('site-licenses', [I::class, 'licenses']);
    Route::get('site-items', [I::class, 'browse']);
    Route::get('site-items/kit-status', [I::class, 'kitStatus']);
    Route::post('site-items/submit', [I::class, 'submit']);
    Route::get('site-packages/{versionId}', [I::class, 'package'])->whereNumber('versionId');
});
