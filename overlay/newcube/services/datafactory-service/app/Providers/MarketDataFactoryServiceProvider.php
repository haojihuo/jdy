<?php

namespace App\Providers;

use App\Http\Controllers\MarketDataFactoryController;
use App\Http\Middleware\MarketInternalToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2-market: MG —— 数据工厂的应用市场内部口（M3 §3.5 E4）。overlay 新增文件，
 * 由 overlay/patches.d/59-market-services.mjs 在 bootstrap/providers.php 加一行注册；不改上游 routes 文件。
 *
 * 为什么不挂 api 组：api 组上有审计 D 包的 Jdy2DataFactoryServiceGuard，它对 /internal/* 要求通用服务间口令
 * （INTERNAL_TOKEN_ENFORCE 打开后缺口令就 403），市场口有自己的专用口令，不应再被那一道卡住；
 * 也不挂上游 api.php 的 ensure.default.company.id.header（它会给缺企业头的请求补一个缺省企业，这里必须缺头即拒）。
 * 控制器只读 JSON 体和路由参数，不需要 api 组里的别的中间件。
 *
 * 口令：config('jdy2_market.token') ← .env 的 DATAFACTORY_MARKET_TOKEN（MD 包部署脚本写入）。
 */
class MarketDataFactoryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware([MarketInternalToken::class])
            ->prefix('api/v1/internal/market/datafactory')
            ->group(function (): void {
                Route::post('/data-sources/delete', [MarketDataFactoryController::class, 'deleteSources']);
                Route::post('/flows/suspend', [MarketDataFactoryController::class, 'suspend']);
                Route::post('/flows/resume', [MarketDataFactoryController::class, 'resume']);
                Route::get('/apps/{appId}/objects', [MarketDataFactoryController::class, 'objects']);
                Route::get('/objects', [MarketDataFactoryController::class, 'objectsMulti']);
                Route::get('/flows/{flowId}/output', [MarketDataFactoryController::class, 'flowOutput']);
                Route::get('/usage', [MarketDataFactoryController::class, 'usage']);
                Route::post('/flows/delete', [MarketDataFactoryController::class, 'deleteFlows']);
            });
    }
}
