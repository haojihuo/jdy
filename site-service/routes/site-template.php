<?php

use App\SiteTemplate\Http\TemplateController;
use Illuminate\Support\Facades\Route;

/*
 * 官网模板（契约 product/74 §7），由 routes/api.php 末尾自动 require。
 * 权限和官网其他接口一样：site.tenant（企业管理员 / 核验过的代建人员）；会写草稿的再过 f_website；预览另有每家每分钟的次数。
 */
Route::prefix('v1/website/templates')->middleware(['site.tenant'])->group(function (): void {
    $key = '[a-z0-9][a-z0-9_-]{0,63}';
    Route::get('/', [TemplateController::class, 'index']);
    Route::post('/draft-preview', [TemplateController::class, 'draftPreview'])->middleware('throttle:site-template-preview');
    Route::post('/{key}/start', [TemplateController::class, 'start'])->where('key', $key)->middleware(['site.feature', 'throttle:site-template-write']);
    Route::middleware(['site.site'])->group(function () use ($key): void {
        Route::post('/{key}/preview', [TemplateController::class, 'preview'])->where('key', $key)->middleware('throttle:site-template-preview');
        Route::post('/{key}/use', [TemplateController::class, 'use'])->where('key', $key)->middleware(['site.feature', 'throttle:site-template-write']);
        Route::post('/undo', [TemplateController::class, 'undo'])->middleware(['site.feature', 'throttle:site-template-write']);
    });
});
