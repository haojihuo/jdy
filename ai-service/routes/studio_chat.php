<?php

/*
 * B1（契约 30 · 2.1–2.3）：工作台会话改名、能力清单、粘贴文字的原文。由 routes/api.php 末尾 require（已在 /api 前缀下）。
 * 分组中间件与 ai_rules.php 一致；非 GET 路由登记在 PlanGate（RouteCoverageTest 会检查）。
 * 空白会话走原来的 POST /sessions（带 blank），发送走原来的 POST /sessions/{s}/chat。
 */

use App\Domain\Context\Http\ContextController;
use App\Http\Controllers\SessionController;
use App\Http\Controllers\StudioController;
use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai')->middleware([RequireGatewayToken::class, AiAccessControl::class, \App\Domain\CubeBuild\Http\BoundSessionGuard::class, PlanGate::class])->group(function () {
    Route::put('/sessions/{session}/name', [SessionController::class, 'rename'])->whereNumber('session');
    Route::get('/sessions/{session}/studio-caps', [StudioController::class, 'caps'])->whereNumber('session');
    Route::get('/sessions/{session}/attachments/{attachment}/text', [ContextController::class, 'text'])->whereNumber('session')->whereNumber('attachment');
});
