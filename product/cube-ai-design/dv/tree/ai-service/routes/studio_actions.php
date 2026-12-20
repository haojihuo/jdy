<?php

/*
 * B3（契约 30 · 2.5 ~ 2.7）：待确认操作、记忆库、规则批量添加。由 routes/api.php 末尾 require（已在 /api 前缀下）。
 * 分组中间件与 ai_rules.php 一致；非 GET 路由在 PlanGate::FREE 里登记（确认「生成演示数据」时由 PlanGate::actionScene 判额度）。
 */

use App\Domain\Actions\Http\ActionsController;
use App\Domain\Memory\Http\MemoriesController;
use App\Domain\Rules\Http\RulesController;
use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai')->middleware([RequireGatewayToken::class, AiAccessControl::class, \App\Domain\CubeBuild\Http\BoundSessionGuard::class, PlanGate::class])->group(function () {
    // 待确认操作：只有 confirm 会真正执行，而且只认提出的本人
    Route::get('/sessions/{session}/actions', [ActionsController::class, 'index'])->whereNumber('session');
    Route::get('/sessions/{session}/actions/{action}', [ActionsController::class, 'show'])->whereNumber('session')->whereNumber('action');
    Route::post('/sessions/{session}/actions/{action}/confirm', [ActionsController::class, 'confirm'])->whereNumber('session')->whereNumber('action');
    Route::post('/sessions/{session}/actions/{action}/reject', [ActionsController::class, 'reject'])->whereNumber('session')->whereNumber('action');

    // 记忆库：企业级写入要 AI 管理员，会话级要编辑权限
    Route::get('/memories', [MemoriesController::class, 'index']);
    Route::post('/memories', [MemoriesController::class, 'store']);
    Route::put('/memories/{memory}', [MemoriesController::class, 'update'])->whereNumber('memory');
    Route::delete('/memories/{memory}', [MemoriesController::class, 'destroy'])->whereNumber('memory');

    // 规则：从模板一次加多条
    Route::post('/rules/batch', [RulesController::class, 'batch']);
});
