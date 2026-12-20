<?php

namespace App\Modules\SiteItems;

use App\Modules\Core\Services\MarketEvents;
use App\Modules\SiteItems\Fulfillers\SiteItemFulfiller;
use App\Modules\SiteItems\Services\KitSync;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Modules\Trade\Services\Fulfillers;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Q1 · 官网素材商品与审核（契约 product/29 §1 Q1，交接 product/site-handoff/Q1.md）：
 *   - 配置 config('market_site_items.*')，开关并进 market.features.site_items（MARKET_SITE_ITEMS_ENABLED，默认 true）；
 *   - 履约 SITE_ITEM（只发授权）；
 *   - 路由在模块目录 routes.php（api 前缀 + api 组）。
 * 审核挂点在 Listing\Services\ReviewPipeline 的三处 if 行（见 Services\SiteReview）。
 */
final class SiteItemsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'market_site_items');
    }

    public function boot(): void
    {
        if (config('market.features.site_items') === null) {
            config(['market.features.site_items' => (bool) config('market_site_items.enabled', true)]);
        }
        Fulfillers::register(SiteTypes::FULFILL, SiteItemFulfiller::class);
        // Q2 回写：版本过审 / 驳回 / 撤回、商品下架 / 重新上架 → POST site-service kit/versions/{id}/status（只管经 Q2 提交的包）
        MarketEvents::on('catalog.version.status', [KitSync::class, 'onVersionStatus']);
        MarketEvents::on('catalog.product.status', [KitSync::class, 'onProductStatus']);
        if (! $this->app->routesAreCached()) {
            Route::middleware('api')->prefix('api')->group(__DIR__.'/routes.php');
        }
    }
}
