<?php

namespace App\Providers;

use App\Http\Controllers\MarketInstancesController;
use App\Http\Middleware\MarketInternalToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2-market: MG —— 表单数据的应用市场内部口（M3 §3.5 E6 数据迁移、示例数据）。overlay 新增文件，
 * 由 overlay/patches.d/59-market-services.mjs 在 bootstrap/providers.php 加一行注册；不改上游 routes 文件。
 * 路由动作指向独立控制器（不能用 Provider 自己的方法，route:cache 序列化不了）。
 *
 * 不挂 api 组：api 组上有审计 C 包、委托 F 包挂的守卫（表单访问权限、内部调用方口令、计费额度等），
 * 它们按「登录用户 / 网关转发」的请求设计；这里是 installer 本机直连、只认市场口令（MarketInternalToken），
 * 不需要也不应被那些守卫按别的口令卡住。控制器只读 JSON 体和路由参数。
 *
 * 口令：config('jdy2_market.token') ← .env 的 FORMS_MARKET_TOKEN（MD 包部署脚本写入）。
 */
class MarketFormsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware([MarketInternalToken::class])
            ->prefix('api/v1/internal/market/instances')
            ->group(function (): void {
                Route::post('/bulk-patch', [MarketInstancesController::class, 'bulkPatch']);
                Route::post('/bulk-patch/{migrationId}/revert', [MarketInstancesController::class, 'revert']);
                Route::post('/demo-seed', [MarketInstancesController::class, 'demoSeed']);
                Route::post('/demo-purge', [MarketInstancesController::class, 'demoPurge']);
                Route::post('/query', [MarketInstancesController::class, 'query']);
            });
    }
}
