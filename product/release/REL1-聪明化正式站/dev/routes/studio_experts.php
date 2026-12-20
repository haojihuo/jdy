<?php

/*
 * B4（契约 30 · 2.8）：专家团队。由 routes/api.php 末尾 require（已在 /api 前缀下）。
 * 分组中间件与 ai_rules.php 一致；PUT 不调模型，登记在 PlanGate::FREE。
 */

use App\Domain\Expert\Http\ExpertTeamController;
use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai')->middleware([RequireGatewayToken::class, AiAccessControl::class, \App\Domain\CubeBuild\Http\BoundSessionGuard::class, PlanGate::class])->group(function () {
    Route::get('/sessions/{session}/experts', [ExpertTeamController::class, 'show'])->whereNumber('session');
    Route::put('/sessions/{session}/experts', [ExpertTeamController::class, 'update'])->whereNumber('session');
});
