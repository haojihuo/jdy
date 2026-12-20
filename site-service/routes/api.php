<?php

use App\Http\Controllers\AssetController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\PreviewController;
use App\Http\Controllers\PublishController;
use App\Http\Controllers\SiteController;
use App\Http\Controllers\SourceController;
use Illuminate\Support\Facades\Route;

/*
 * S1 · 企业端 /api/v1/website/*（网关 WebsiteBridge 原样转发）与平台端 /api/v1/website-admin/*。
 * 写操作（POST/PUT/PATCH）过 site.feature（f_website）；DELETE 与 unpublish 不拦（降级后也能删、能撤）。
 * 其他包的路由文件 routes/site-*.php 在本文件末尾自动 require（S1-接口 §7）。
 */
$page = '[a-z][a-z0-9-]{0,31}';
$sec = '[a-z0-9][a-z0-9_-]{0,23}';

Route::prefix('v1/website')->middleware(['site.tenant'])->group(function () use ($page, $sec): void {
    // 不需要已开通
    Route::get('/site', [SiteController::class, 'show']);
    Route::post('/site', [SiteController::class, 'store'])->middleware('site.feature');
    Route::post('/site/validate', [SiteController::class, 'validateConfig']);
    Route::get('/slug-check', [SiteController::class, 'slugCheck']);
    Route::get('/catalog/themes', [SiteController::class, 'themes']);
    Route::get('/catalog/sections', [SiteController::class, 'sections']);

    Route::middleware(['site.site'])->group(function () use ($page, $sec): void {
        Route::get('/overview', [SiteController::class, 'overview']);
        Route::get('/stats', [SiteController::class, 'stats']);
        Route::get('/pages', [PageController::class, 'index']);
        Route::get('/sources', [SourceController::class, 'index']);
        Route::get('/preview/html', [PreviewController::class, 'html']);
        Route::get('/publish/check', [PublishController::class, 'check']);
        Route::get('/versions', [PublishController::class, 'versions']);
        Route::get('/versions/{v}', [PublishController::class, 'version'])->whereNumber('v');
        Route::get('/assets', [AssetController::class, 'index']);
        Route::delete('/assets/{id}', [AssetController::class, 'destroy'])->whereNumber('id');
        Route::delete('/pages/{key}', [PageController::class, 'destroy'])->where('key', $page);
        Route::delete('/pages/{key}/sections/{id}', [PageController::class, 'destroySection'])->where(['key' => $page, 'id' => $sec]);
        Route::post('/unpublish', [PublishController::class, 'unpublish']);
        Route::post('/preview', [PreviewController::class, 'issue']);
        Route::post('/sources/preview', [SourceController::class, 'preview']);

        Route::middleware(['site.feature'])->group(function () use ($page, $sec): void {
            Route::put('/site/config', [SiteController::class, 'putConfig']);
            Route::patch('/site/settings', [SiteController::class, 'patchSettings']);
            Route::patch('/site/slug', [SiteController::class, 'patchSlug']);
            Route::post('/pages', [PageController::class, 'store']);
            Route::put('/pages-order', [PageController::class, 'order']);
            Route::patch('/pages/{key}', [PageController::class, 'update'])->where('key', $page);
            Route::post('/pages/{key}/sections', [PageController::class, 'addSection'])->where('key', $page);
            Route::patch('/pages/{key}/sections/{id}', [PageController::class, 'updateSection'])->where(['key' => $page, 'id' => $sec]);
            Route::put('/pages/{key}/sections-order', [PageController::class, 'orderSections'])->where('key', $page);
            Route::post('/publish', [PublishController::class, 'publish']);
            Route::post('/versions/{v}/rollback', [PublishController::class, 'rollback'])->whereNumber('v');
            Route::post('/assets', [AssetController::class, 'store']);
        });
    });
});

Route::prefix('v1/website-admin')->middleware(['site.platform'])->group(function (): void {
    Route::get('/ping', [PlatformController::class, 'ping']);
    Route::get('/catalog', [PlatformController::class, 'catalog']);
});

// 扩展点：其他包的路由文件
$files = glob(__DIR__.'/site-*.php') ?: [];
sort($files);
foreach ($files as $file) {
    require $file;
}
