<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2OpsConfigController;
use App\Http\Middleware\InjectOpsConfigMenu;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 平台后台 W4：功能配置总览（overlay 新增文件；方案 product/admin-plan/A4 §2.3 C2，契约 product/22 W4）。
 * 由 AiBridgeServiceProvider::register() 在 Jdy2AdminMenuServiceProvider 之后带起（同 M1 的做法，不加 providers.php 锚点）。
 *
 *  1. 路由（登录即可进，控制器再判平台超管 / 管理员；Jdy2PlatformRouteGuard 的 ops/config 规则先拦一道）：
 *       GET  /api/v1/ops/config/status
 *       POST /api/v1/ops/config/probe
 *  2. 菜单（InjectOpsConfigMenu）：booted 里追加到 api 组末尾 = 最内层，响应阶段最先注入，之后才经过
 *     Jdy2GatewayResponseFilter（隐藏名单）、Jdy2PlatformMenuGrouper（分组）、Jdy2DelegationMenu（委托会话裁掉平台管理）。
 *     不用「插到 Grouper 紧后面」：Jdy2AdminMenuServiceProvider::place() 若被再调一次，Grouper 会挪到注入器的内侧。
 *     它只在响应阶段干活、读的是鉴权中间件已写好的 attributes，放最内层不受鉴权顺序影响。
 *     顺序由 Jdy2OpsConfigGatewayTest::test_menu_injector_order_on_real_app 兜底。
 *  配置：config/jdy2_ops_config.php（OPS_CONFIG_STATUS_ENABLED 等，缺省即可用，apply-overlay 不用写 .env）。
 */
class Jdy2OpsConfigServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_ops_config'))) {
            $this->app['config']->set('jdy2_ops_config', [
                'enabled' => true,
                'status_file' => '/opt/jdy2/run/config-status.json',
                'probe_dir' => '/opt/jdy2/run/config-probe',
                'stale_seconds' => 900,
                'probe_min_interval' => 60,
                'max_bytes' => 2097152,
            ]);
        }
    }

    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            Route::get('/ops/config/status', [Jdy2OpsConfigController::class, 'status']);
            Route::post('/ops/config/probe', [Jdy2OpsConfigController::class, 'probe']);
        });

        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** InjectOpsConfigMenu 追加到 api 组末尾（最内层）。可重复调用（先删再追加）。 */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== InjectOpsConfigMenu::class));
        $api[] = InjectOpsConfigMenu::class;
        $router->middlewareGroup('api', $api);
    }
}
