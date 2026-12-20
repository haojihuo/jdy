<?php

namespace App\Providers;

use App\Http\Middleware\InjectPageAdminMenu;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * 平台后台 X5：自定义页面配置 + 平台模板（overlay 新增文件；契约 product/23 X5）。
 * 由 AiBridgeServiceProvider::register() 带起（同 W4，不加 providers.php 锚点）。
 *
 * 不新增网关路由：接口照常走已有的转发
 *   /api/v1/pages/admin/*    → page-service  /api/v1/pages/admin/*   （PageBridgeController）
 *   /api/v1/survey/admin/*   → survey-service /api/v1/survey/admin/*  （SurveyBridgeController）
 * 身份由 Jdy2PlatformRouteGuard 的 pages|survey/admin 规则（need platform_admin）先拦，两个服务再各自核一遍。
 * 这里只挂菜单注入器 InjectPageAdminMenu：booted 里追加到 api 组末尾（最内层），与 Jdy2OpsConfigServiceProvider 同法。
 */
class Jdy2PageAdminServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 菜单开关 JDY2_PAGE_ADMIN_MENU（缺省 true）；不另建 config 文件（同 W4 在 register 里给缺省）
        if (! is_array($this->app['config']->get('jdy2_page_admin'))) {
            $this->app['config']->set('jdy2_page_admin', [
                'menu' => filter_var(env('JDY2_PAGE_ADMIN_MENU', true), FILTER_VALIDATE_BOOL),
            ]);
        }
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** InjectPageAdminMenu 追加到 api 组末尾（最内层）。可重复调用（先删再追加）。 */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== InjectPageAdminMenu::class));
        $api[] = InjectPageAdminMenu::class;
        $router->middlewareGroup('api', $api);
    }
}
