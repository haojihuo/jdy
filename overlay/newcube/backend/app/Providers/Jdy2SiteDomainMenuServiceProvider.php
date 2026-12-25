<?php

namespace App\Providers;

use App\Http\Middleware\InjectSiteDomainMenu;
use App\Http\Middleware\InjectWebsiteMenu;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * 官网自有域名 D3：企业端「官网 → 域名」菜单（overlay 新增文件）。由 AiBridgeServiceProvider::register() 带起。
 * 开关 JDY2_SITE_DOMAIN_MENU，缺省 false：前端 dist 换成带这一页的版本后再打开。
 */
class Jdy2SiteDomainMenuServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_site_domain_menu'))) {
            $this->app['config']->set('jdy2_site_domain_menu', [
                'enabled' => filter_var(env('JDY2_SITE_DOMAIN_MENU', false), FILTER_VALIDATE_BOOL),
            ]);
        }
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** 放在 InjectWebsiteMenu 紧外层（它先建「官网」，本类再补子项）；没有它就不挂。可重复调用。 */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== InjectSiteDomainMenu::class));
        $at = array_search(InjectWebsiteMenu::class, $api, true);
        if ($at !== false) {
            array_splice($api, (int) $at, 0, [InjectSiteDomainMenu::class]);
        }
        $router->middlewareGroup('api', $api);
    }
}
