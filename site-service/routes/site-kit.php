<?php

/*
 * Q2 服务商素材工具（Partner Kit）路由。契约 product/29 Q2；接口 product/site-handoff/Q2-包格式.md §7、Q2.md §2。
 * 由 S1 routes/api.php 末尾自动 require（已在 /api 之下）。
 *
 *   /api/v1/website/kit/*            伙伴中心工作台：S1 site.tenant（网关口令 + 企业管理员）+ 开关 + 「当前企业是正常服务商」
 *   /api/v1/internal/site/kit/*      Q1 / Q5 内部：X-Internal-Service-Token（网关不转发 /api/v1/internal/*）
 */

use App\SitePartnerKit\Http\Controllers\KitInternalController as In;
use App\SitePartnerKit\Http\Controllers\KitWorkbenchController as Wb;
use App\SitePartnerKit\Http\Middleware\RequireKitEnabled;
use App\SitePartnerKit\Http\Middleware\RequireKitInternal;
use App\SitePartnerKit\Http\Middleware\RequireKitPartner;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/website/kit')->middleware(['site.tenant', RequireKitEnabled::class, RequireKitPartner::class])->group(function () {
    Route::get('me', [Wb::class, 'me']);
    Route::get('packages', [Wb::class, 'index']);
    Route::post('packages', [Wb::class, 'store']);
    Route::post('import', [Wb::class, 'import']);
    Route::get('packages/{id}', [Wb::class, 'show'])->whereNumber('id');
    Route::put('packages/{id}/files', [Wb::class, 'putFiles'])->whereNumber('id');
    Route::post('packages/{id}/images', [Wb::class, 'upload'])->whereNumber('id');
    Route::post('packages/{id}/validate', [Wb::class, 'validateDraft'])->whereNumber('id');
    Route::post('packages/{id}/preview', [Wb::class, 'preview'])->whereNumber('id');
    Route::post('packages/{id}/submit', [Wb::class, 'submit'])->whereNumber('id');
    Route::get('packages/{id}/versions', [Wb::class, 'versions'])->whereNumber('id');
    Route::post('packages/{id}/versions/{vid}/resend', [Wb::class, 'resend'])->whereNumber(['id', 'vid']);
    Route::get('packages/{id}/export', [Wb::class, 'export'])->whereNumber('id');
    Route::delete('packages/{id}', [Wb::class, 'destroy'])->whereNumber('id');
});

Route::prefix('v1/internal/site/kit')->middleware([RequireKitInternal::class, RequireKitEnabled::class])->group(function () {
    Route::post('validate', [In::class, 'validatePackage']);
    Route::post('preview', [In::class, 'preview']);
    Route::get('installed', [In::class, 'installed']);
    Route::get('versions/{id}', [In::class, 'show'])->whereNumber('id');
    Route::get('versions/{id}/package', [In::class, 'package'])->whereNumber('id');
    Route::post('versions/{id}/status', [In::class, 'status'])->whereNumber('id');
});
