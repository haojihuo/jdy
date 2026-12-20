<?php

use App\Http\Controllers\FollowsController;
use App\Http\Controllers\GenerateController;
use App\Http\Controllers\LinksController;
use App\Http\Controllers\RulesController;
use App\Http\Controllers\TriggersController;
use App\Http\Controllers\WritebacksController;
use Illuminate\Support\Facades\Route;

/*
 * 全部接口都只从网关进来（/api/v1/docgen/* 转发到这里），带内部口令和企业、用户信息。
 * 没有公开接口，没有给别的服务直接调的接口。
 */
Route::prefix('v1/docgen')->middleware(['gateway.context', 'actor', 'throttle:docgen-api'])->group(function (): void {
    // 规则（企业管理员）
    Route::get('/rules', [RulesController::class, 'index']);
    Route::post('/rules', [RulesController::class, 'store']);
    Route::get('/rules/available', [RulesController::class, 'available']);   // 列表页「生成」按钮：所有看得到这个栏目的人
    Route::get('/rules/{id}', [RulesController::class, 'show'])->whereNumber('id');
    Route::put('/rules/{id}', [RulesController::class, 'update'])->whereNumber('id');
    Route::delete('/rules/{id}', [RulesController::class, 'destroy'])->whereNumber('id');
    Route::post('/rules/{id}/enable', [RulesController::class, 'enable'])->whereNumber('id');
    Route::post('/rules/{id}/disable', [RulesController::class, 'disable'])->whereNumber('id');
    Route::get('/rules/{id}/triggers', [TriggersController::class, 'index'])->whereNumber('id');   // 最近的自动生成（企业管理员）
    Route::get('/rules/{id}/writebacks', [WritebacksController::class, 'index'])->whereNumber('id');   // 最近的回写（企业管理员）
    Route::get('/rules/{id}/follows', [FollowsController::class, 'index'])->whereNumber('id');   // 最近的跟随更新（企业管理员）
    Route::get('/meta/fields', [RulesController::class, 'fields']);
    Route::get('/meta/columns', [RulesController::class, 'columns']);

    // 手工生成
    Route::middleware('throttle:docgen-trigger')->group(function (): void {
        Route::post('/preview', [GenerateController::class, 'preview']);
        Route::post('/run', [GenerateController::class, 'run']);
        Route::post('/jobs/{id}/items/{itemId}/retry', [GenerateController::class, 'retry'])->whereNumber(['id', 'itemId']);
        Route::post('/triggers/{id}/retry', [TriggersController::class, 'retry'])->whereNumber('id');   // 没成的自动生成重试（企业管理员）
        Route::post('/writebacks/{id}/retry', [WritebacksController::class, 'retry'])->whereNumber('id');   // 没成的回写重试（企业管理员）
        Route::post('/follows/{id}/retry', [FollowsController::class, 'retry'])->whereNumber('id');   // 没成的跟随更新重试（企业管理员）
        Route::post('/links/follow', [FollowsController::class, 'apply']);   // 并单出来的单据：手工「按来源更新」
    });
    Route::get('/jobs/{id}', [GenerateController::class, 'job'])->whereNumber('id');

    // 上查下查
    Route::get('/links', [LinksController::class, 'index']);
    Route::post('/links/{id}/void', [LinksController::class, 'void'])->whereNumber('id');
});
require app_path('Market/routes.php'); // jdy2-market: MG 应用市场内部口（路由和逻辑都在 app/Market）
require __DIR__.'/customer_stats.php'; // W3（契约 22）：客户中心统计内部口（custops 调）
