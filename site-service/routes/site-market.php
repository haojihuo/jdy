<?php

use App\SiteMarket\Http\SiteMarketController as C;
use Illuminate\Support\Facades\Route;

/*
 * Q5 · 企业端「主题与区块市场」（网关 /api/v1/website/market/* 原样转发；契约 product/29 §1 Q5、J4）。
 * 由 S1 的 routes/api.php 末尾自动 require。全部 site.tenant（网关口令 + 企业管理员 + SITE_ENABLED）；
 * 改站点的「应用」另过 f_website（site.feature）。买 / 领取不在这里——跳应用市场下单（market-service）。
 */
Route::prefix('v1/website/market')->middleware(['site.tenant'])->group(function (): void {
    Route::get('/catalog', [C::class, 'catalog']);
    Route::get('/mine', [C::class, 'mine']);
    Route::post('/refresh', [C::class, 'refresh'])->middleware('throttle:site-market-refresh');
    Route::get('/status', [C::class, 'status']);
    Route::get('/editor-sections', [C::class, 'editorSections']);
    Route::post('/try-on', [C::class, 'tryOn']);
    Route::delete('/editor-sections/{key}', [C::class, 'removeEditorSection'])->where('key', '[a-z][a-z0-9_]{1,40}');
    Route::post('/apply', [C::class, 'apply'])->middleware('site.feature');
});
