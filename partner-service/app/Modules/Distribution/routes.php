<?php

/*
 * 官网 Q4 · 分销中心（partner 侧）。由 DistributionServiceProvider 以 /api 前缀加载。
 *   内部：GET /api/v1/internal/partner/distribution/subject?subject_id=（internal.token，billing 计提时调）
 *   伙伴端：GET /api/v1/partner/distribution/{overview, commissions}
 */

use App\Modules\Distribution\Http\Controllers\InternalController as I;
use App\Modules\Distribution\Http\Controllers\PartnerController as P;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/internal/partner/distribution')->middleware(['internal.token', 'throttle:partner-internal'])->group(function () {
    Route::get('subject', [I::class, 'subject']);
});

Route::prefix('v1/partner/distribution')->middleware('partner.web')->group(function () {
    Route::get('overview', [P::class, 'overview']);
    Route::get('commissions', [P::class, 'commissions']);
});
