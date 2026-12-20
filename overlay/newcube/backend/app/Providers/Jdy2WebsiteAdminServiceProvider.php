<?php

namespace App\Providers;

use App\Http\Middleware\InjectWebsiteAdminMenu;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * 企业官网 S5：平台后台「企业官网」菜单（overlay 新增文件；契约 product/28 §1 S5，交接单 product/site-handoff/S5.md）。
 * 由 AiBridgeServiceProvider::register() 带起（同 X5，不加 providers.php 锚点）。
 *
 * 不新增网关路由：/api/v1/website-admin/* 由 S1 的 WebsiteBridge 转发到 site-service；守卫规则（need platform_admin）由 S1 加，
 * 细的权限点在 config/jdy2_ops_perm.php（S5 段）。这里只挂菜单注入器：booted 里追加到 api 组末尾（最内层）。
 */
class Jdy2WebsiteAdminServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_website_admin'))) {
            $this->app['config']->set('jdy2_website_admin', [
                'menu' => filter_var(env('JDY2_WEBSITE_ADMIN_MENU', true), FILTER_VALIDATE_BOOL),
            ]);
        }
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** InjectWebsiteAdminMenu 追加到 api 组末尾（最内层）。可重复调用（先删再追加）。 */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== InjectWebsiteAdminMenu::class));
        $api[] = InjectWebsiteAdminMenu::class;
        $router->middlewareGroup('api', $api);
    }
}
