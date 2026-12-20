<?php

/* MS2 · Marketplace 路由（撮合制，feature:marketplace 只拦写；默认关） */

use App\Modules\Marketplace\Http\Controllers\MarketplaceController as M;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market/partner')->middleware(['market.web', 'feature:marketplace'])->group(function () {
    Route::get('marketplace', [M::class, 'mine']);
    Route::post('marketplace/onboarding', [M::class, 'onboard']);
    Route::post('marketplace/switch-requests', [M::class, 'requestSwitch']);
});

Route::prefix('v1/market/admin')->middleware(['market.admin', 'feature:marketplace'])->group(function () {
    Route::get('marketplace', [M::class, 'adminIndex']);
    Route::post('marketplace/onboardings/{subjectId}/review', [M::class, 'reviewOnboarding'])->whereNumber('subjectId');
    Route::post('marketplace/switch-requests/{no}/review', [M::class, 'reviewSwitch']);
});
