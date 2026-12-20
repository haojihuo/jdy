<?php

namespace App\Providers;

use App\Http\Middleware\InjectPartnerMenus;
use App\Http\Middleware\Jdy2DistCookieRelay;
use App\Http\Middleware\InjectSiteMarketMenu;
use App\Http\Middleware\InjectWebsiteMenu;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use App\Http\Controllers\Api\V1\Jdy2DistributionLandController;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 官网服务商上架与分销 Q5：三个菜单项的注入（overlay 新增文件；契约 product/29 §1 Q5）。
 * 由 AiBridgeServiceProvider::register() 带起（同 S3 / S5，不加 providers.php 锚点）。
 *
 * 只注册一条免登录路由 GET /api/v1/market-public/distribution/land（Jdy2DistributionLandController，未登录分销落地）。
 * /api/v1/website/market/* 由 S1 的 WebsiteBridge 原样转发到 site-service；分销接口走现有
 * /api/v1/partner/*（PartnerBridge）与 /api/v1/market/*（MarketBridge，admin/** 只放平台管理员）。
 *
 * 配置（缺省即可用，apply-overlay 不用写 .env）：
 *   JDY2_SITE_MARKET_MENU=true          企业端「官网 → 主题与区块市场」
 *   MARKET_DISTRIBUTION_ENABLED=true    伙伴中心「分销中心」、平台「分销报表」（同契约 J7 的总开关名；网关只用它决定菜单）
 */
class Jdy2SiteMarketMenuServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_site_market_menu'))) {
            $this->app['config']->set('jdy2_site_market_menu', [
                'market' => filter_var(env('JDY2_SITE_MARKET_MENU', true), FILTER_VALIDATE_BOOL),
                'distribution' => filter_var(env('MARKET_DISTRIBUTION_ENABLED', true), FILTER_VALIDATE_BOOL),
                'delegate' => filter_var(env('SITE_DELEGATE_ENABLED', true), FILTER_VALIDATE_BOOL),
                'site_kit' => filter_var(env('SITE_PARTNER_KIT_ENABLED', true), FILTER_VALIDATE_BOOL),
            ]);
        }
    }

    public function boot(): void
    {
        // 未登录分销落地（Q4 变更记录 4）：免登录、只读、限流；登录后的 touch 走现有 /api/v1/market/*（MarketBridge）
        Route::middleware(['api', 'throttle:60,1,jdy2-dist-land:'])->prefix('api/v1')->group(function (): void {
            Route::get('/market-public/distribution/land', [Jdy2DistributionLandController::class, 'land']);
        });
        // 未登录落地种下的 jdy2_dist cookie：touch / 下单时补进请求体（MarketBridge 不转 cookie）
        Route::pushMiddlewareToGroup('api', Jdy2DistCookieRelay::class);
        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /**
     * 放在 InjectPartnerMenus 紧外层（它先建「合作伙伴中心」）；没有它就放在 InjectWebsiteMenu 紧外层；都没有就追加到末尾。
     * 都在 Jdy2PlatformMenuGrouper 内层（Grouper 插在 InjectMarketMenus / InjectPartnerMenus 之前）。可重复调用（先删再插）。
     */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== InjectSiteMarketMenu::class));
        $at = array_search(InjectPartnerMenus::class, $api, true);
        if ($at === false) {
            $at = array_search(InjectWebsiteMenu::class, $api, true);
        }
        $at = $at === false ? count($api) : (int) $at;
        // 平台「分销报表」要先注入、后分组：不论 booted 先后，都不能排到 Grouper 外层
        $g = array_search(Jdy2PlatformMenuGrouper::class, $api, true);
        if ($g !== false && $at <= (int) $g) {
            $at = (int) $g + 1;
        }
        array_splice($api, $at, 0, [InjectSiteMarketMenu::class]);
        $router->middlewareGroup('api', $api);
    }
}
