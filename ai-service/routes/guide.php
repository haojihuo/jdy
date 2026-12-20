<?php

/*
 * 平台教程问答（product/guide/01-方案.md）。由 routes/api.php 末尾 require（已在 /api 前缀下）。
 * 挂在 platform-content 下：网关 Jdy2PlatformRouteGuard 对这个前缀要求 platform_admin；GuideGate 再判一次平台企业 + AI 管理员。
 * PlanGate：整组 FREE（点数记平台企业）。权限点：提问 ops:ai:guide:view；资料库 ops:ai:guide-kb:view / edit。
 */

use App\Domain\Guide\Http\GuideChatController as Chat;
use App\Domain\Guide\Http\GuideConfigController as Config;
use App\Domain\Guide\Http\GuideConversationController as Conversation;
use App\Domain\Guide\Http\GuideLibraryController as Library;
use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai/platform-content/guide')->middleware([RequireGatewayToken::class, AiAccessControl::class, PlanGate::class])->group(function () {
    Route::get('/sessions', [Chat::class, 'sessions']);
    Route::post('/sessions', [Chat::class, 'create']);
    Route::get('/sessions/{session}', [Chat::class, 'show'])->whereNumber('session');
    Route::delete('/sessions/{session}', [Chat::class, 'destroy'])->whereNumber('session');
    Route::post('/sessions/{session}/ask', [Chat::class, 'ask'])->whereNumber('session');
    Route::post('/sessions/{session}/ask/stream', [Chat::class, 'stream'])->whereNumber('session');
    Route::get('/turns/{turn}', [Chat::class, 'turn'])->whereNumber('turn');
    Route::post('/turns/{turn}/cancel', [Chat::class, 'cancel'])->whereNumber('turn');
    Route::post('/turns/{turn}/feedback', [Chat::class, 'feedback'])->whereNumber('turn');
    Route::get('/images/{name}', [Chat::class, 'image'])->where('name', '[a-z0-9][a-z0-9._-]{0,118}');

    // R3 对话上下文：AI 记得什么、手动整理、清空 / 新开话题
    Route::get('/sessions/{session}/conversation', [Conversation::class, 'show'])->whereNumber('session');
    Route::post('/sessions/{session}/conversation/compress', [Conversation::class, 'compress'])->whereNumber('session');
    Route::post('/sessions/{session}/conversation/clear', [Conversation::class, 'clear'])->whereNumber('session');

    // 配置助手（product/34 第 7 节）：附件、确认卡、第二个人审核、审计
    Route::get('/sessions/{session}/attachments', [Config::class, 'files'])->whereNumber('session');
    Route::post('/sessions/{session}/attachments', [Config::class, 'upload'])->whereNumber('session');
    Route::post('/sessions/{session}/attachments/{attachment}/retry', [Config::class, 'retry'])->whereNumber('session')->whereNumber('attachment');
    Route::delete('/sessions/{session}/attachments/{attachment}', [Config::class, 'deleteFile'])->whereNumber('session')->whereNumber('attachment');
    Route::get('/sessions/{session}/cards', [Config::class, 'cards'])->whereNumber('session');
    Route::get('/cards/{card}', [Config::class, 'card'])->whereNumber('card');
    Route::post('/cards/{card}/approve', [Config::class, 'approve'])->whereNumber('card');
    Route::post('/cards/{card}/reject', [Config::class, 'reject'])->whereNumber('card');
    Route::get('/config/changes', [Config::class, 'changes']);
    Route::get('/config/audit', [Config::class, 'audit']);
    Route::post('/config/changes/{change}/approve', [Config::class, 'reviewApprove'])->whereNumber('change');
    Route::post('/config/changes/{change}/reject', [Config::class, 'reviewReject'])->whereNumber('change');
    Route::post('/config/changes/{change}/withdraw', [Config::class, 'withdraw'])->whereNumber('change');

    Route::get('/entries', [Library::class, 'index']);
    Route::post('/entries', [Library::class, 'store']);
    Route::get('/entries/{entry}', [Library::class, 'show'])->whereNumber('entry');
    Route::put('/entries/{entry}', [Library::class, 'update'])->whereNumber('entry');
    Route::post('/entries/{entry}/status', [Library::class, 'status'])->whereNumber('entry');
    Route::post('/entries/{entry}/pending', [Library::class, 'resolvePending'])->whereNumber('entry');
    Route::get('/entries/{entry}/revisions/{revision}', [Library::class, 'revision'])->whereNumber('entry')->whereNumber('revision');
    Route::post('/entries/{entry}/revisions/{revision}/restore', [Library::class, 'restore'])->whereNumber('entry')->whereNumber('revision');
    Route::post('/rebuild', [Library::class, 'rebuild']);
    Route::get('/builds', [Library::class, 'builds']);
    Route::post('/images', [Library::class, 'uploadImage']);
    Route::get('/gaps', [Library::class, 'gaps']);
    Route::put('/gaps/{gap}', [Library::class, 'handleGap'])->whereNumber('gap');
    Route::get('/eval', [Library::class, 'evalReport']);
});
