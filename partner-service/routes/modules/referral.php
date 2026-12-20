<?php

/*
 * PR 包路由（服务商推广：邀请码 / 落地页 / 票据 / 绑定 / 治理；product/19 §2）。routes/api.php 已带 /api 前缀。
 *
 *   公开（不鉴权，控制器内按 IP / 码限流；nginx 直通，不经网关）：
 *     GET  /api/v1/partner-public/referral/r/{code}     ← nginx 把 /r/<码> 改写到这里
 *     GET  /api/v1/partner-public/referral/landing?t=
 *     GET  /api/v1/partner-public/referral/logo?t=
 *   内部（internal.token，给 PR2 网关）：
 *     POST /api/v1/internal/partner/referral/attach-user
 *     POST /api/v1/internal/partner/referral/bind
 *     GET  /api/v1/internal/partner/referral/ticket-check
 *   伙伴端 / 企业端（网关转发 /api/v1/partner/**）：/api/v1/partner/referral/{partner/*, company*}
 *   平台端（网关只放平台管理员）：/api/v1/partner/admin/referral/**
 */

use App\Modules\Referral\Http\Controllers\AdminController as A;
use App\Modules\Referral\Http\Controllers\CompanyController as C;
use App\Modules\Referral\Http\Controllers\InternalController as I;
use App\Modules\Referral\Http\Controllers\PartnerController as P;
use App\Modules\Referral\Http\Controllers\PublicController as Pub;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/partner-public/referral')->group(function () {
    Route::get('r/{code}', [Pub::class, 'go'])->where('code', '[A-Za-z0-9]{1,32}');
    Route::get('landing', [Pub::class, 'landing']);
    Route::get('logo', [Pub::class, 'logo']);
});

Route::prefix('v1/internal/partner/referral')->middleware('internal.token')->group(function () {
    Route::post('attach-user', [I::class, 'attachUser']);
    Route::post('bind', [I::class, 'bind']);
    Route::get('ticket-check', [I::class, 'ticketCheck']);
});

Route::prefix('v1/partner/referral')->middleware('partner.web')->group(function () {
    Route::get('partner/code', [P::class, 'code']);
    Route::post('partner/code/rotate', [P::class, 'rotate']);
    Route::get('partner/funnel', [P::class, 'funnel']);
    Route::get('partner/customers', [P::class, 'customers']);
    Route::get('company', [C::class, 'show']);
    Route::post('company/change-request', [C::class, 'changeRequest']);
});

Route::prefix('v1/partner/admin/referral')->middleware('partner.admin')->group(function () {
    Route::get('bindings', [A::class, 'bindings']);
    Route::get('bindings/{companyId}', [A::class, 'binding'])->whereNumber('companyId');
    Route::get('changes', [A::class, 'changes']);
    Route::post('changes', [A::class, 'request']);
    Route::post('changes/{id}/approve', [A::class, 'approve'])->whereNumber('id');
    Route::post('changes/{id}/reject', [A::class, 'reject'])->whereNumber('id');
    Route::get('anomalies', [A::class, 'anomalies']);
    Route::get('funnel', [A::class, 'funnel']);
    Route::get('subjects', [A::class, 'subjects']);
});
