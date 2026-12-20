<?php

/*
 * AG2（契约 17 · A7/A8/A9）：生成规则、能力匹配表、自定义页面需求书。由 routes/api.php 末尾 require（已在 /api 前缀下）。
 * 业务接口分组与 api.php 第 2 组一致：RequireGatewayToken → AiAccessControl → PlanGate；
 * 非 GET 路由已在 PlanGate 的 COSTLY / FREE 里登记（RouteCoverageTest 会检查）。
 * 网关 /api/v1/ai-generator/* 已整体转发，不用改网关。
 */

use App\Domain\CapabilityFit\Http\FitController;
use App\Domain\CustomPage\Http\CustomPagesController;
use App\Domain\Rules\Http\RulesController;
use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai')->middleware([RequireGatewayToken::class, AiAccessControl::class, \App\Domain\CubeBuild\Http\BoundSessionGuard::class, PlanGate::class])->group(function () {
    // 企业：生成规则（平台规则只读 + 开关；本企业规则增删改）。写操作控制器里要求 AI 管理员
    Route::get('/rules', [RulesController::class, 'index']);
    Route::get('/rules/templates', [RulesController::class, 'templates']);
    Route::post('/rules', [RulesController::class, 'store']);
    Route::put('/rules/{rule}', [RulesController::class, 'update'])->whereNumber('rule');
    Route::delete('/rules/{rule}', [RulesController::class, 'destroy'])->whereNumber('rule');
    Route::put('/rules/{rule}/switch', [RulesController::class, 'switch'])->whereNumber('rule');

    // 平台：平台级生成规则（控制器里只认平台企业超管）
    Route::get('/platform-rules', [RulesController::class, 'platformIndex']);
    Route::post('/platform-rules', [RulesController::class, 'platformStore']);
    Route::put('/platform-rules/{rule}', [RulesController::class, 'platformUpdate'])->whereNumber('rule');
    Route::delete('/platform-rules/{rule}', [RulesController::class, 'platformDestroy'])->whereNumber('rule');

    // studio：能力匹配表
    Route::get('/sessions/{session}/capability-fit', [FitController::class, 'show'])->whereNumber('session');
    Route::post('/sessions/{session}/capability-fit/generate', [FitController::class, 'generate'])->whereNumber('session');
    Route::put('/sessions/{session}/capability-fit/{point}', [FitController::class, 'override'])->whereNumber('session')->where('point', '[A-Za-z0-9_\-]{1,64}');

    // studio：自定义页面（需求书 / 生成状态 / 重试）
    Route::get('/sessions/{session}/custom-pages', [CustomPagesController::class, 'index'])->whereNumber('session');
    Route::put('/sessions/{session}/custom-pages/{page}', [CustomPagesController::class, 'update'])->whereNumber('session')->whereNumber('page');
    Route::post('/sessions/{session}/custom-pages/{page}/generate-spec', [CustomPagesController::class, 'generateSpec'])->whereNumber('session')->whereNumber('page');
    Route::post('/sessions/{session}/custom-pages/{page}/publish', [CustomPagesController::class, 'publish'])->whereNumber('session')->whereNumber('page');
});
