<?php

/*
 * MB · Pricing 路由（契约 §3）：
 *   /api/v1/market/partner/pricing/**     伙伴「定价助手」
 *   /api/v1/market/admin/price-rules/**   平台「定价规则」（发布审批走 Core 的 /admin/dual-reviews）
 */

use App\Modules\Pricing\Http\Controllers\AdminPriceRuleController as A;
use App\Modules\Pricing\Http\Controllers\PartnerPricingController as P;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market/partner/pricing')->middleware(['market.web', 'feature:partner_listing'])->group(function () {
    Route::post('validate', [P::class, 'validate']);
    Route::get('policy', [P::class, 'policy']);
    Route::get('needs-adjust', [P::class, 'needsAdjust']);
    Route::get('reference', [P::class, 'reference']);
    Route::get('change-quota', [P::class, 'changeQuota']); // MKI：改价额度（近 30 天）
});

Route::prefix('v1/market/admin/price-rules')->middleware('market.admin')->group(function () {
    Route::get('fields', [A::class, 'fields']);
    Route::get('diff', [A::class, 'diff']);
    Route::post('trial', [A::class, 'trial']);
    Route::get('preview', [A::class, 'preview']);
    Route::get('/', [A::class, 'index']);
    Route::post('/', [A::class, 'store']);
    Route::get('{id}', [A::class, 'show'])->whereNumber('id');
    Route::put('{id}', [A::class, 'update'])->whereNumber('id');
    Route::post('{id}/submit', [A::class, 'submit'])->whereNumber('id');
    Route::post('{id}/rollback', [A::class, 'rollback'])->whereNumber('id');
    Route::get('{id}/impact', [A::class, 'impact'])->whereNumber('id');
});
