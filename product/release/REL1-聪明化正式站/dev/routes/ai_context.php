<?php

/*
 * AG1（契约 17 · A1/A4/A5）：模型主备、附件、联网调研。由 routes/api.php 末尾 require（已在 /api 前缀下）。
 * 业务接口分组与 api.php 第 2 组一致：RequireGatewayToken → AiAccessControl → PlanGate；
 * 非 GET 路由已在 PlanGate 的 COSTLY / FREE 里登记（RouteCoverageTest 会检查）。
 */

use App\Domain\Context\Http\ContextController;
use App\Domain\Context\Http\ConversationController;
use App\Domain\Context\Http\ModelsController;
use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai')->middleware([RequireGatewayToken::class, AiAccessControl::class, \App\Domain\CubeBuild\Http\BoundSessionGuard::class, PlanGate::class])->group(function () {
    // studio：附件与调研笔记
    Route::get('/sessions/{session}/context', [ContextController::class, 'show'])->whereNumber('session');
    Route::post('/sessions/{session}/attachments', [ContextController::class, 'upload'])->whereNumber('session');
    Route::post('/sessions/{session}/attachments/{attachment}/retry', [ContextController::class, 'retry'])->whereNumber('session')->whereNumber('attachment');
    Route::delete('/sessions/{session}/attachments/{attachment}', [ContextController::class, 'destroy'])->whereNumber('session')->whereNumber('attachment');
    Route::post('/sessions/{session}/research', [ContextController::class, 'research'])->whereNumber('session');

    // R3 对话上下文：AI 记得什么、手动整理、清空 / 新开话题（工作台会话 + AI 问数会话）
    Route::get('/sessions/{session}/conversation', [ConversationController::class, 'studio'])->whereNumber('session');
    Route::post('/sessions/{session}/conversation/compress', [ConversationController::class, 'studioCompress'])->whereNumber('session');
    Route::post('/sessions/{session}/conversation/clear', [ConversationController::class, 'studioClear'])->whereNumber('session');
    Route::get('/insight/sessions/{session}/conversation', [ConversationController::class, 'insight'])->whereNumber('session');
    Route::post('/insight/sessions/{session}/conversation/compress', [ConversationController::class, 'insightCompress'])->whereNumber('session');
    Route::post('/insight/sessions/{session}/conversation/clear', [ConversationController::class, 'insightClear'])->whereNumber('session');

    // 企业：联网 / 附件开关
    Route::get('/context/settings', [ContextController::class, 'settings']);
    Route::put('/context/settings', [ContextController::class, 'saveSettings']);

    // 平台：模型主备状态、手动切换、探测（控制器里只认平台企业超管）
    Route::get('/models/status', [ModelsController::class, 'status']);
    Route::put('/models/{purpose}/pin', [ModelsController::class, 'pin'])->where('purpose', '[a-z]+');
    Route::post('/models/{purpose}/probe', [ModelsController::class, 'probe'])->where('purpose', '[a-z]+');
    Route::post('/models/probe-providers', [ModelsController::class, 'probeProviders']);
});
