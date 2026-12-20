<?php

/* MS2 · Trial 路由（总控补充：试装 / 演示环境；feature:demo_trial 只拦写，默认关） */

use App\Modules\Trial\Http\Controllers\TrialController as T;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market')->middleware(['market.web', 'feature:demo_trial'])->group(function () {
    Route::get('trials', [T::class, 'index']);
    Route::post('trials', [T::class, 'store']);
    Route::get('trials/{no}', [T::class, 'show']);
});
Route::prefix('v1/market')->middleware('market.web')->group(function () {
    Route::post('trials/{no}/end', [T::class, 'end']);
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('trials', [T::class, 'adminIndex']);
    Route::post('trials/{no}/end', [T::class, 'adminEnd']);
});
