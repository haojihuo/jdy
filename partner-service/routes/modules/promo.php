<?php

/*
 * PV · 服务商推广视频（契约 product/19；方案 product/18 §2.1）。
 *   /api/v1/partner/promo/**              合作伙伴中心「推广」页（partner.web）
 *   /api/v1/partner/admin/promo/**        平台端「推广模板」（partner.admin）
 *   /api/v1/partner-public/promo/**       帧印回调（验签）与签名下载：不经网关登录，nginx 直接转发（见 product/promo-handoff/PV.md）
 * 总开关 PARTNER_PROMO_VIDEO_ENABLED=false 时全部返回 FEATURE_DISABLED（回调返回 503 让帧印稍后重试）。
 */

use App\Modules\Promo\Http\Controllers\AdminPromoController as A;
use App\Modules\Promo\Http\Controllers\PartnerPromoController as P;
use App\Modules\Promo\Http\Controllers\PublicPromoController as X;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/partner/promo')->middleware('partner.web')->group(function () {
    Route::get('overview', [P::class, 'overview']);
    Route::get('templates', [P::class, 'templates']);
    Route::post('templates/{id}/generate', [P::class, 'generate'])->whereNumber('id');
    Route::get('renders', [P::class, 'renders']);
    Route::get('renders/{id}', [P::class, 'render'])->whereNumber('id');
    Route::post('renders/{id}/download-link', [P::class, 'downloadLink'])->whereNumber('id');
    Route::get('settings', [P::class, 'getSettings']);
    Route::put('settings', [P::class, 'saveSettings']);
    Route::get('funnel', [P::class, 'funnel']);
});

Route::prefix('v1/partner/admin/promo')->middleware('partner.admin')->group(function () {
    Route::get('templates', [A::class, 'index']);
    Route::post('templates', [A::class, 'create']);
    Route::get('templates/{id}', [A::class, 'show'])->whereNumber('id');
    Route::put('templates/{id}', [A::class, 'update'])->whereNumber('id');
    Route::post('templates/{id}/editor-link', [A::class, 'editorLink'])->whereNumber('id');
    Route::post('templates/{id}/sync', [A::class, 'sync'])->whereNumber('id');
    Route::post('templates/{id}/preview', [A::class, 'preview'])->whereNumber('id');
    Route::post('templates/{id}/preview/refresh', [A::class, 'refreshPreview'])->whereNumber('id');
    Route::post('templates/{id}/file-link', [A::class, 'fileLink'])->whereNumber('id');
    Route::post('templates/{id}/cover', [A::class, 'cover'])->whereNumber('id');
    Route::post('templates/{id}/list', [A::class, 'list'])->whereNumber('id');
    Route::post('templates/{id}/unlist', [A::class, 'unlist'])->whereNumber('id');
});

Route::prefix('v1/partner-public/promo')->middleware('throttle:120,1')->group(function () {
    Route::post('zhenyin/webhook', [X::class, 'webhook']);
    Route::get('files/{kind}/{id}', [X::class, 'file'])->whereIn('kind', ['render', 'preview', 'cover'])->whereNumber('id');
});
