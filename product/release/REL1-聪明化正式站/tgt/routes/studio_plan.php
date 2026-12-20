<?php

/*
 * 计划模式（契约 43 · 4.1）：原型数据、数据条数、记住模式、处理会失效项。由 routes/api.php 末尾 require（已在 /api 前缀下）。
 * 中间件组与 studio_chat.php 完全一致；非 GET 路由登记在 PlanGate（RouteCoverageTest 会检查）：
 * edit-mode 在 FREE，resolve 并进 COSTLY 的 chat 一行（会调模型出下一版）。
 * accept / refine / reject 沿用 api.php 里的老路由，只加可选参数。
 */

use App\Domain\CubeBuild\Http\BoundSessionGuard;
use App\Http\Controllers\PlanController;
use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai')->middleware([RequireGatewayToken::class, AiAccessControl::class, BoundSessionGuard::class, PlanGate::class])->group(function () {
    Route::get('/sessions/{session}/proposals/{proposal}/preview', [PlanController::class, 'preview'])->whereNumber('session')->whereNumber('proposal');
    Route::get('/sessions/{session}/proposals/{proposal}/impact', [PlanController::class, 'impact'])->whereNumber('session')->whereNumber('proposal');
    Route::put('/sessions/{session}/edit-mode', [PlanController::class, 'editMode'])->whereNumber('session');
    Route::post('/sessions/{session}/proposals/{proposal}/resolve', [PlanController::class, 'resolve'])->whereNumber('session')->whereNumber('proposal');
});
