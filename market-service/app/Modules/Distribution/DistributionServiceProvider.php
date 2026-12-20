<?php

namespace App\Modules\Distribution;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 官网 Q4 · 商品分销（product/29 J6；接口 product/site-handoff/Q4-分销接口.md）。AppServiceProvider 按目录自动注册。
 * 路由由本模块自己加载（/api 前缀 + api 组，与 routes/api.php 一致），不占 routes/modules（契约 29 Q4 白名单只含本目录）。
 * 钱一律在 billing 算（J8）：这里只管卖家比例设置、分销链接、点击与 30 天最后点击归因、下单时把分销人 + 比例快照写进订单行。
 */
final class DistributionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'market_distribution');
    }

    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            Route::prefix('api')->middleware('api')->group(__DIR__.'/routes.php');
        }
    }
}
