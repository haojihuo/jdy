<?php

use App\Http\Controllers\Biz\HazardsController;
use App\Http\Controllers\Biz\StatsController;
use Illuminate\Support\Facades\Route;

/* 已在 /api 前缀 + hs.identity 中间件之内（见 base-kit routes/api.php） */
Route::get('/hazards', [HazardsController::class, 'index'])->middleware('hs.can:hazard.view');
Route::get('/hazards/mine', [HazardsController::class, 'mine']);
Route::get('/hazards/pending-review', [HazardsController::class, 'pending']);
Route::post('/hazards', [HazardsController::class, 'store'])->middleware('hs.idempotent');
Route::get('/hazards/{id}', [HazardsController::class, 'show'])->whereNumber('id');
Route::put('/hazards/{id}', [HazardsController::class, 'update'])->whereNumber('id');
Route::post('/hazards/{id}/rectify', [HazardsController::class, 'rectify'])->whereNumber('id')->middleware('hs.idempotent');
Route::post('/hazards/{id}/review', [HazardsController::class, 'review'])->whereNumber('id')->middleware('hs.idempotent');

Route::get('/stats/overview', [StatsController::class, 'overview'])->middleware('hs.can:hazard.stats');
