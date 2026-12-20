<?php

/*
 * N2 推广佣金（服务商体系 V2，product/20 §3 N2）。routes/api.php 已带 /api 前缀。
 *   内部（internal.token，billing 计提时查归属 + 等级）：GET /api/v1/internal/partner/commission/attribution?company_id=&at=
 *   伙伴端（网关转发 /api/v1/partner/**）：/api/v1/partner/commission/{overview, items, statements, statements/{id}, withdraw}
 * 平台端页面直接调 billing 的 /api/v1/billing/admin/commission/*（数据在 billing）。
 */

use App\Modules\Commission\Http\Controllers\InternalController as I;
use App\Modules\Commission\Http\Controllers\PartnerController as P;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/internal/partner/commission')->middleware(['internal.token', 'throttle:partner-internal'])->group(function () {
    Route::get('attribution', [I::class, 'attribution']);
});

Route::prefix('v1/partner/commission')->middleware('partner.web')->group(function () {
    Route::get('overview', [P::class, 'overview']);
    Route::get('items', [P::class, 'items']);
    Route::get('statements', [P::class, 'statements']);
    Route::get('statements/{id}', [P::class, 'statement'])->whereNumber('id');
    Route::post('withdraw', [P::class, 'withdraw']);
});
