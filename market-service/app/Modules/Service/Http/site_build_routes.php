<?php

/*
 * 官网建设（Q3，契约 product/29 J5）。由 ServiceServiceProvider::boot 加载（routes/modules 不在 Q3 白名单，这里自带 /api 前缀与 api 组）。
 */

use App\Modules\Service\Http\Controllers\SiteBuildController as SB;
use Illuminate\Support\Facades\Route;

Route::prefix('api')->middleware('api')->group(function () {
    Route::get('v1/market/service/site-build/milestone-template', [SB::class, 'template'])->middleware('market.web');
    Route::get('v1/internal/market/site-build/work-orders', [SB::class, 'workOrders'])->middleware('market.internal');
});
