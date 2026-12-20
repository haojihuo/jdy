<?php

use App\SiteAi\Http\SiteAiController;
use Illuminate\Support\Facades\Route;

/*
 * S4 · 官网 AI 起稿与改写（企业端，网关 /api/v1/website/ai/* 原样转发）。由 S1 的 routes/api.php 末尾自动 require。
 * 花点数的三个写接口另过 f_website（site.feature）；查选项、查进度只要 site.tenant。
 */
Route::prefix('v1/website/ai')->middleware((array) config('site_ai.middleware', ['site.tenant']))->group(function (): void {
    Route::get('/options', [SiteAiController::class, 'options']);
    Route::get('/drafts/latest', [SiteAiController::class, 'latestDraft']);
    Route::get('/drafts/{id}', [SiteAiController::class, 'showDraft'])->where('id', '[A-Za-z0-9]{32}');
    Route::middleware((array) config('site_ai.feature_middleware', ['site.feature']))->group(function (): void {
        Route::post('/drafts', [SiteAiController::class, 'startDraft']);
        Route::post('/rewrite', [SiteAiController::class, 'rewrite']);
        Route::post('/seo', [SiteAiController::class, 'seo']);
    });
});
