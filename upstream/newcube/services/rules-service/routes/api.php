<?php

use App\Http\Controllers\PlansController;
use App\Http\Controllers\RulesController;
use App\Http\Controllers\TenantSelfCrudProbeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 联调/验收：租户库 MySQL + Mongo 最小 CRUD 探针；请求头 X-Company-Id
    Route::post('/tenant/self-crud-probe', TenantSelfCrudProbeController::class);

    Route::post('/rules/evaluate', [RulesController::class, 'evaluate']);

    // 套餐配置（平台主库 newcube）：主数据 + 限额 + 模块开关
    Route::get('/plans', [PlansController::class, 'index']);
    Route::get('/plans/{id}', [PlansController::class, 'show'])->whereNumber('id');
    Route::post('/plans', [PlansController::class, 'store']);
    Route::put('/plans/{id}', [PlansController::class, 'update'])->whereNumber('id');
    Route::delete('/plans/{id}', [PlansController::class, 'destroy'])->whereNumber('id');
});
