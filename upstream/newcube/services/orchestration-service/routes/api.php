<?php

use App\Http\Controllers\OrchestrationController;
use App\Http\Controllers\TenantSelfCrudProbeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 联调/验收：租户库 MySQL + Mongo 最小 CRUD 探针；请求头 X-Company-Id
    Route::post('/tenant/self-crud-probe', TenantSelfCrudProbeController::class);

    Route::post('/orchestrate/demo-order', [OrchestrationController::class, 'demoOrderPipeline']);
});
