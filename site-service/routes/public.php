<?php

use App\Http\Controllers\PreviewController;
use App\Http\Controllers\PublicController;
use App\SiteTemplate\Http\TemplateController;
use Illuminate\Support\Facades\Route;

/*
 * 公开入口（不登录、不进 web 组）：/site-api/v1/*（nginx 反代给已发布站点用）与 /site-preview/*（预览 iframe）。
 */
Route::prefix('site-api/v1')->middleware(['site.public'])->group(function (): void {
    $key = '[a-z0-9]{20}';
    Route::post('/s/{key}/leads', [PublicController::class, 'lead'])->where('key', $key)->middleware('throttle:site-lead');
    Route::post('/s/{key}/visit', [PublicController::class, 'visit'])->where('key', $key)->middleware('throttle:site-visit');
    Route::get('/s/{key}/items', [PublicController::class, 'items'])->where('key', $key)->middleware('throttle:site-items');
});
// nginx 兜底：站点维护 / 下线时也要能出页面，所以不过 site.enabled
Route::get('site-api/v1/fallback', [PublicController::class, 'fallback'])->middleware('throttle:site-fallback');

// 官网模板的示例网页（契约 74）：平台自己写的内容，公开
Route::get('site-preview/tpl/{key}/{path?}', [TemplateController::class, 'demo'])
    ->where(['key' => '[a-z0-9][a-z0-9_-]{0,63}', 'path' => '.*'])
    ->middleware(['site.preview']);

Route::get('site-preview/{token}/{path?}', [PreviewController::class, 'serve'])
    ->where(['token' => '[a-f0-9]{64}', 'path' => '.*'])
    ->middleware(['site.preview']);
