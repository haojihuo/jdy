<?php

use App\SiteLibrary\Http\LibraryController as C;
use Illuminate\Support\Facades\Route;

/*
 * 平台素材库（契约 product/50）：只读。权限与 GET /v1/website/assets 一致（site.tenant + 已开通官网）。
 * 由 S1 的 routes/api.php 末尾自动 require；网关 /api/v1/website/* 原样转发，不用改网关。
 */
Route::prefix('v1/website/library')->middleware(['site.tenant', 'site.site'])->group(function (): void {
    Route::get('/facets', [C::class, 'facets']);
    Route::get('/items', [C::class, 'items']);
    Route::get('/items/{id}', [C::class, 'show'])->where('id', '[a-z0-9][a-z0-9-]{1,62}');
    Route::get('/sets', [C::class, 'sets']);
    Route::get('/resolve', [C::class, 'resolve']);
});
