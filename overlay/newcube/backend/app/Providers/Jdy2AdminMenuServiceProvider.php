<?php

namespace App\Providers;

use App\Http\Middleware\InjectBillingPlatformMenu;
use App\Http\Middleware\InjectMarketMenus;
use App\Http\Middleware\InjectPartnerMenus;
use App\Http\Middleware\InjectPlanCenterMenu;
use App\Http\Middleware\Jdy2GatewayResponseFilter;
use App\Http\Middleware\Jdy2PlatformMenuGrouper;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * 平台后台 M1：「平台管理」菜单分组（overlay 新增文件；方案 product/admin-plan/A1 §4.1 第 3 步）。
 * 由 AiBridgeServiceProvider::register() 带起（同 Survey / PlanCenter 的做法），不加 providers.php 锚点。
 *
 * 只做一件事：所有 Provider 启动完之后（booted），把 Jdy2PlatformMenuGrouper 插进 api 组，
 * 位置 = INNER 里最靠前（最外层）那个注入器的索引处，也就是比它们都外层 —— 响应阶段在所有平台菜单注入完成之后才分组。
 *
 * 和别的 booted 回调的先后关系：
 *  - Jdy2DelegationServiceProvider 的 booted 把 Jdy2DelegationMenu prepend 到 0：不论先后，它都是最外层，委托裁剪仍最后执行；
 *  - MarketBridgeServiceProvider 的 booted 把 InjectMarketMenus 插到 InjectPartnerMenus 的位置：Market 在 providers.php 里注册，
 *    本 Provider 经 AiBridge 注册、启动在它之后，booted 回调也在它之后，所以这里看到的已是 Market 的最终位置。
 *    即使顺序反过来（Market 后插），它插在 Partner 的位置，仍在 Grouper 内层（唯一例外：关掉伙伴菜单注入时 Market 会被放到 0）。
 *  顺序由 Jdy2PlatformMenuGrouperTest::test_middleware_order_on_real_app 兜底。
 */
class Jdy2AdminMenuServiceProvider extends ServiceProvider
{
    /** 平台菜单注入器（以及 InjectPlanCenterMenu：它看顶层 platform-manage，放内层不受分组影响） */
    public const INNER = [
        InjectMarketMenus::class,
        InjectPartnerMenus::class,
        InjectBillingPlatformMenu::class,
        InjectPlanCenterMenu::class,
        Jdy2GatewayResponseFilter::class,
    ];

    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_platform_menu'))) {
            $this->app['config']->set('jdy2_platform_menu', ['enabled' => false, 'groups' => []]);
        }
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** Grouper 插到 INNER 中最靠前的那个之前；一个都没有就追加到末尾。可重复调用（先删再插）。 */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== Jdy2PlatformMenuGrouper::class));
        $at = count($api);
        foreach (self::INNER as $cls) {
            $i = array_search($cls, $api, true);
            if ($i !== false) {
                $at = min($at, (int) $i);
            }
        }
        array_splice($api, $at, 0, [Jdy2PlatformMenuGrouper::class]);
        $router->middlewareGroup('api', $api);
    }
}
