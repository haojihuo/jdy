<?php

/* MS2 · MarketFulfil 路由（契约 §3：/api/v1/internal/partner/market/fulfil/**，只给 market-service 调，网关不转发） */

use App\Modules\MarketFulfil\Http\Controllers\MarketFulfilController as F;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/internal/partner/market/fulfil')->middleware('partner.internal')->group(function () {
    Route::post('cooperations', [F::class, 'cooperation']);
    Route::post('delegation-drafts', [F::class, 'delegationDraft']);
    Route::post('trial-sandboxes', [F::class, 'trialSandbox']);
    Route::delete('trial-sandboxes/{no}', [F::class, 'destroyTrial']);
});
