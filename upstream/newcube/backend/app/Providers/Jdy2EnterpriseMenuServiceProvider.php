<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2DelegationMenu;
use App\Http\Middleware\Jdy2EnterpriseMenuArranger;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * 企业端左侧栏整理（overlay 新增文件，2026-12-10）。由 AiBridgeServiceProvider::register() 最后带起，不加 providers.php 锚点。
 * booted 里把 Jdy2EnterpriseMenuArranger 放到 api 组 Jdy2DelegationMenu 紧后面（没有委托中间件时放最前）：
 * 比所有 Inject*Menu 与 Jdy2PlatformMenuGrouper 都外层 → 响应阶段最后整理；委托裁剪仍是最外层。
 */
class Jdy2EnterpriseMenuServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_enterprise_menu'))) {
            $this->app['config']->set('jdy2_enterprise_menu', ['enabled' => false]);
        }
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== Jdy2EnterpriseMenuArranger::class));
        $d = array_search(Jdy2DelegationMenu::class, $api, true);
        array_splice($api, $d === false ? 0 : (int) $d + 1, 0, [Jdy2EnterpriseMenuArranger::class]);
        $router->middlewareGroup('api', $api);
    }
}
