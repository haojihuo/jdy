<?php

/*
 * 官网自有域名与 CDN（契约 product/51；字段见 接口.md）。由 routes/api.php 末尾按文件名自动 require，已在 /api 之下。
 * 官网机转发入口 /site-api/v1/origin/* 不在 /api 下，由 SiteDomainServiceProvider 注册。
 */

use App\SiteDomain\Http\CdnAdminController as A;
use App\SiteDomain\Http\DomainController as D;
use App\SiteDomain\Http\SuperAdminOnly;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/website')->middleware(['site.tenant', 'site.site'])->group(function (): void {
    Route::get('domains', [D::class, 'index']);
    Route::post('domains', [D::class, 'store'])->middleware('site.feature');
    Route::post('domains/{id}/check', [D::class, 'check'])->whereNumber('id')->middleware('site.feature');
    Route::post('domains/{id}/primary', [D::class, 'primary'])->whereNumber('id')->middleware('site.feature');
    Route::delete('domains/{id}', [D::class, 'destroy'])->whereNumber('id');
});

Route::prefix('v1/website-admin/cdn')->middleware(['site.platform', SuperAdminOnly::class])->group(function (): void {
    Route::get('settings', [A::class, 'settings']);
    Route::put('settings', [A::class, 'update']);
    Route::post('test', [A::class, 'test']);
    Route::get('domains', [A::class, 'domains']);
    foreach (['approve', 'suspend', 'resume', 'recheck', 'whitelist'] as $do) {
        Route::post('domains/{id}/'.$do, [A::class, $do])->whereNumber('id');
    }
    Route::delete('domains/{id}', [A::class, 'destroy'])->whereNumber('id');
    Route::post('rotate-origin-key', [A::class, 'rotate']);
    Route::post('origin-auth/retry', [A::class, 'retryAuth']);
    Route::get('usage', [A::class, 'usage']);
    Route::get('events', [A::class, 'events']);
    Route::get('egress-ips', [A::class, 'egressIps']);
});
