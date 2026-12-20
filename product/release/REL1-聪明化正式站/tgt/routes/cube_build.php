<?php

/*
 * AI 鼠标搭建（契约 product/37 第 6 节）。由 routes/api.php 末尾 require，已在 /api 前缀与 api 中间件组里。
 * 开关 JDY2_AI_CUBE_BUILDER_ENABLED 默认关：除 status 外全部 404。
 */

use App\Domain\CubeBuild\Http\CubeBuildController as C;
use App\Domain\CubeBuild\Http\CubeTicketController;
use App\Http\Middleware\AiAccessControl;
use App\Http\Middleware\PlanGate;
use App\Http\Middleware\RequireGatewayToken;
use App\Http\Middleware\RequireInternalToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai/cube-build')->middleware([RequireGatewayToken::class, AiAccessControl::class, PlanGate::class])->group(function (): void {
    Route::get('/status', [C::class, 'status']);

    Route::prefix('systems/{app}')->whereNumber('app')->group(function (): void {
        Route::get('/', [C::class, 'system']);
        Route::post('/open', [C::class, 'open']);
        Route::post('/unbind', [C::class, 'unbind']);
        Route::get('/snapshot', [C::class, 'snapshot']);
        Route::post('/lease', [C::class, 'acquire']);
        Route::post('/lease/renew', [C::class, 'renew']);
        Route::post('/lease/release', [C::class, 'release']);
        Route::post('/lease/request', [C::class, 'requestLease']);
        Route::post('/preview', [C::class, 'preview']);
    });

    Route::post('/runs', [C::class, 'start']);
    Route::get('/runs', [C::class, 'index']);
    Route::prefix('runs/{run}')->whereNumber('run')->group(function (): void {
        Route::get('/', [C::class, 'show']);
        Route::post('/claim', [C::class, 'claim']);
        Route::post('/steps/{step}/ticket', [C::class, 'ticket'])->where('step', '[a-z0-9]{1,48}');
        Route::post('/steps/{step}/verify', [C::class, 'verify'])->where('step', '[a-z0-9]{1,48}');
        Route::post('/receipts', [C::class, 'receipts']);
        Route::post('/replan', [C::class, 'replan']);
        Route::post('/pause', [C::class, 'pause']);
        Route::post('/resume', [C::class, 'resume']);
        Route::post('/stop', [C::class, 'stop']);
        Route::post('/speed', [C::class, 'speed']);
        Route::post('/batches/{batch}/retract', [C::class, 'retract'])->where('batch', '[a-z0-9]{1,48}');
        Route::post('/batches/{batch}/retry', [C::class, 'retry'])->where('batch', '[a-z0-9]{1,48}');
        Route::get('/events', [C::class, 'events']);
        Route::get('/summary', [C::class, 'summary']);
    });
});

Route::prefix('v1/ai/internal/cube/tickets')->middleware([RequireInternalToken::class])->group(function (): void {
    Route::post('/consume', [CubeTicketController::class, 'consume']);
    Route::post('/report', [CubeTicketController::class, 'report']);
});
