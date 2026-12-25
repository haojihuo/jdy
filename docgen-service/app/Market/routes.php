<?php

use App\Market\Http\MarketRulesController;
use App\Market\Http\RequireMarketToken;
use Illuminate\Support\Facades\Route;

/*
 * 应用市场内部口（jdy2-market: MG；契约 product/15 §6.2）。由 routes/api.php 末尾一行 require 进来，所以完整路径是
 * /api/v1/internal/market/docgen/*。只给本机服务直连（installer；解析口另给网关），网关只转发 /api/v1/docgen/*，
 * 不会把这里暴露出去；带反代头的请求在 RequireMarketToken 里直接 404。
 * 不挂 gateway.context / actor：调用方是服务，不是登录用户。
 */
Route::prefix('v1/internal/market/docgen')->group(function (): void {
    Route::middleware(RequireMarketToken::class)->group(function (): void {
        Route::get('/rules', [MarketRulesController::class, 'export']);
        Route::get('/usage', [MarketRulesController::class, 'quota']);         // 商店自检统一的用量口（data.used），内容同下
        Route::get('/rules/quota', [MarketRulesController::class, 'quota']);   // 商店自检：规则已用几条、上限几条
        Route::post('/rules/import', [MarketRulesController::class, 'import']);
        Route::post('/rules/create', [MarketRulesController::class, 'create']);   // kit DocgenPort::createRule（原始模式）
        Route::post('/rules/enable', [MarketRulesController::class, 'enable']);
        Route::post('/rules/set-enabled', [MarketRulesController::class, 'setEnabled']);   // kit DocgenPort::setEnabled
        Route::post('/rules/suspend', [MarketRulesController::class, 'suspend']);
        Route::post('/rules/resume', [MarketRulesController::class, 'resume']);
        Route::post('/rules/delete', [MarketRulesController::class, 'delete']);
    });
    // 只读解析（网关运行时授权闸门用）：市场口令或网关入站口令都认
    Route::middleware(RequireMarketToken::class.':resolver')->group(function (): void {
        Route::get('/rules/{id}/system', [MarketRulesController::class, 'system'])->whereNumber('id');
        Route::get('/resolve', [MarketRulesController::class, 'resolve']);
    });
});
