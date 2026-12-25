<?php

/*
 * 应用市场（MG 包，契约 15 §6.2 E1）：由 routes/api.php 末尾 require，所以已经在 /api 前缀与 api 中间件组里。
 *
 * 1. installer 调的内部口：/api/v1/internal/tools/...
 *    为什么不放 /api/v1/ai/internal/market/...：/api/v1/ai/internal/* 是 X-Ai-Internal-Token 分组的地盘
 *    （RouteCoverageTest 要求那里的路由只挂 RequireInternalToken、且条数固定），市场口用的是另一把口令，
 *    放在 /api/v1/ai 之外既不混口令、也不会被网关的 /api/v1/ai-generator/* 透传规则转出去。
 * 2. 防复制：给面向客户的工具导出 / 复制路由挂 MarketToolCopyGuard（当前 ai-service 没有这类路由时挂 0 条）。
 */

use App\Market\Http\MarketInternalAuth;
use App\Market\Http\MarketToolCopyGuard;
use App\Market\Http\MarketToolsController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/internal/tools')->middleware([MarketInternalAuth::class])->group(function () {
    Route::post('/import', [MarketToolsController::class, 'import']);
    Route::get('/{tool}/export', [MarketToolsController::class, 'export'])->whereNumber('tool');
    Route::post('/{tool}/suspend', [MarketToolsController::class, 'suspend'])->whereNumber('tool');
    Route::post('/{tool}/resume', [MarketToolsController::class, 'resume'])->whereNumber('tool');
    Route::put('/{tool}/module', [MarketToolsController::class, 'markModule'])->whereNumber('tool');
    Route::delete('/{tool}/module', [MarketToolsController::class, 'clearModule'])->whereNumber('tool');
    Route::post('/{tool}/delete', [MarketToolsController::class, 'destroy'])->whereNumber('tool');
});

MarketToolCopyGuard::attach(Route::getRoutes()->getRoutes());
