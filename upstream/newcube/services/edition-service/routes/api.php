<?php

use App\Http\Controllers\EditionController;
use App\Http\Controllers\TenantSelfCrudProbeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 联调/验收：租户库 MySQL + Mongo 最小 CRUD 探针；请求头 X-Company-Id
    Route::post('/tenant/self-crud-probe', TenantSelfCrudProbeController::class);

    Route::get('/editions', [EditionController::class, 'index']);
    Route::post('/editions', [EditionController::class, 'store']);
});
