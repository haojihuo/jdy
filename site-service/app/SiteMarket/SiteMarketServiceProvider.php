<?php

namespace App\SiteMarket;

use App\SiteMarket\Catalog\EditorSectionFilter;
use App\SiteMarket\Catalog\Ownership;
use App\SiteMarket\Guard\LicensePublishGuard;
use App\SiteMarket\Market\LicenseBook;
use App\SiteMarket\Market\MarketClient;
use Illuminate\Support\ServiceProvider;

/**
 * Q5 主题与区块市场（site-service 侧；契约 product/29 §1 Q5、J4、J7）。S1 的 AppServiceProvider 按
 * app/Site*\/Site*ServiceProvider.php 自动注册本类（S1-接口 §7），不改 bootstrap/providers.php。
 *
 *   - 配置 config('site_market')（app/SiteMarket/config.php）；
 *   - 迁移 app/SiteMarket/Database/migrations（site_market_items）；
 *   - 发布闸门：LicensePublishGuard 打 site.publish_guards 标签（J4：授权失效的主题 / 区块不能再发布）；
 *   - 编辑器目录过滤：EditorSectionFilter 打 site.catalog_filters 标签（S1 / S3 的「添加区块」目录可选用，见 Q5 交接单）；
 *   - 路由在 routes/site-market.php（S1 的 routes/api.php 末尾自动 require）。
 */
class SiteMarketServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'site_market');
        $this->app->bind(Ownership::class);
        $this->app->bind(LicenseBook::class);
        $this->app->bind(MarketClient::class);
        $this->app->bind(\App\SiteMarket\Market\KitKeyMap::class);
        $this->app->tag([LicensePublishGuard::class], 'site.publish_guards');
        $this->app->tag([EditorSectionFilter::class], 'site.catalog_filters');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/migrations');
        // J4 编辑器闸门：「添加区块」列表按授权过滤、新增未授权区块 403（推到 S1 site.tenant 组末尾，在 site.gateway 之后）
        // 组定义在 bootstrap/app.php，HTTP Kernel 解析时会整体重写到路由器上，所以改 Kernel 的组（已解析就立即改，之后解析的也补上）
        $add = static function ($kernel): void {
            try {
                if ($kernel instanceof \Illuminate\Foundation\Http\Kernel && ! in_array(\App\SiteMarket\Http\EditorGate::class, $kernel->getMiddlewareGroups()['site.tenant'] ?? [], true)) {
                    $kernel->appendMiddlewareToGroup('site.tenant', \App\SiteMarket\Http\EditorGate::class);
                }
            } catch (\Throwable) {
                // 没有 site.tenant 组（S1 未就绪）：不挂
            }
        };
        $this->app->afterResolving(\Illuminate\Contracts\Http\Kernel::class, $add);
        if ($this->app->resolved(\Illuminate\Contracts\Http\Kernel::class)) {
            $add($this->app->make(\Illuminate\Contracts\Http\Kernel::class));
        }
    }
}
