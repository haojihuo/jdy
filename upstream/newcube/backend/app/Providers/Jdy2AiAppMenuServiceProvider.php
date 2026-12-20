<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2AiAppMenuFilter;
use App\Http\Middleware\Jdy2DelegationMenu;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * R1（2026-12-17）AI 应用权限：把 Jdy2AiAppMenuFilter 放到 api 组 Jdy2DelegationMenu 紧后面（没有委托中间件时放最前）。
 * 由 AiBridgeServiceProvider::register() 最后一个注册，booted 回调最后执行，所以排在所有菜单注入器之外；
 * 委托裁剪仍是最外层、最后执行（Jdy2DelegationGuardTest 守着）。
 * 关掉：.env 设 JDY2_GW_AI_APP_MENU=false（没配置时默认开，见 register）。
 */
class Jdy2AiAppMenuServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if ($this->app['config']->get('jdy2_guard.ai_app_menu') === null) {
            // 开了配置缓存时 env() 读不到，按默认开
            $v = env('JDY2_GW_AI_APP_MENU');
            $this->app['config']->set('jdy2_guard.ai_app_menu', $v === null ? true : filter_var($v, FILTER_VALIDATE_BOOL));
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
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== Jdy2AiAppMenuFilter::class));
        $d = array_search(Jdy2DelegationMenu::class, $api, true);
        array_splice($api, $d === false ? 0 : (int) $d + 1, 0, [Jdy2AiAppMenuFilter::class]);
        $router->middlewareGroup('api', $api);
    }
}
