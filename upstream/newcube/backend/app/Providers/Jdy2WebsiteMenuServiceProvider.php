<?php

namespace App\Providers;

use App\Http\Middleware\InjectWebsiteMenu;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * 企业官网 S3：企业端「官网」菜单注入（overlay 新增文件；契约 product/28 S3、H2）。
 * 由 AiBridgeServiceProvider::register() 带起（同 X5，不加 providers.php 锚点）。
 *
 * 不注册任何路由：/api/v1/website/* 的转发由 S1 的 WebsiteBridgeServiceProvider 负责。
 * 这里只把 InjectWebsiteMenu 在 booted 里追加到 api 组末尾（最内层，响应阶段最先注入，之后才经过隐藏名单 / 委托裁剪）。
 *
 * 配置（缺省即可用，apply-overlay 不用写 .env）：
 *   JDY2_WEBSITE_MENU=true                      关掉只是不出菜单，接口仍由 site-service 与 f_website 闸门把关
 *   JDY2_WEBSITE_MENU_ROLES=super_admin,admin   能看到菜单的企业角色（super_admin / admin / member）
 */
class Jdy2WebsiteMenuServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_website_menu'))) {
            $roles = array_values(array_filter(array_map('trim', explode(',', (string) env('JDY2_WEBSITE_MENU_ROLES', 'super_admin,admin')))));
            $this->app['config']->set('jdy2_website_menu', [
                'menu' => filter_var(env('JDY2_WEBSITE_MENU', true), FILTER_VALIDATE_BOOL),
                'roles' => $roles,
            ]);
        }
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** InjectWebsiteMenu 追加到 api 组末尾（最内层）。可重复调用（先删再追加）。 */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== InjectWebsiteMenu::class));
        $api[] = InjectWebsiteMenu::class;
        $router->middlewareGroup('api', $api);
    }
}
