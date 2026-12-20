<?php

namespace App\Modules\Distribution;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 官网 Q4 · 分销中心（partner 侧；接口 product/site-handoff/Q4-分销接口.md §4.2）。AppServiceProvider 按目录自动注册。
 *   - 内部口（internal.token）：billing 计提分销佣金时查分销人是否正常、挂哪个企业；
 *   - 伙伴端（partner.web）：分销佣金汇总 / 明细（数据在 billing，经伙伴专用口令取）。选品、链接、点击 / 下单统计在 market（数据在那边）。
 * 路由由本模块自己加载（/api 前缀 + api 组），不占 routes/modules（契约 29 Q4 白名单只含本目录）。
 */
final class DistributionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'distribution');
    }

    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            Route::prefix('api')->middleware('api')->group(__DIR__.'/routes.php');
        }
    }
}
