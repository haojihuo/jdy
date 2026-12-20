<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2ConfigChangeController;
use App\Http\Middleware\InjectConfigChangesMenu;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 平台后台第三波 Y5：配置变更单（overlay 新增文件；A4 §2.4 B 类 / C9，契约 product/24 Y5）。
 * 由 AiBridgeServiceProvider::register() 在 Jdy2OpsConfigServiceProvider 之后带起（同 W4 做法）。
 *
 *  1. 路由（登录即可进，控制器再判平台超管 / 管理员；Jdy2PlatformRouteGuard 的 ops/config* 规则 = platform_admin 先拦一道）：
 *       GET  /api/v1/ops/config-changes/catalog
 *       GET  /api/v1/ops/config-changes            GET /api/v1/ops/config-changes/{id}
 *       POST /api/v1/ops/config-changes            POST /api/v1/ops/config-changes/{id}/approve|reject|withdraw
 *  2. 菜单（InjectConfigChangesMenu）：booted 里追加到 api 组末尾（最内层），同 W4 的 InjectOpsConfigMenu。
 *  配置：config/jdy2_config_changes.php（OPS_CONFIG_CHANGES_ENABLED 缺省 true；OPS_CONFIG_EXECUTOR_ENABLED 缺省 false，由 37 写 .env）。
 *  表：database/migrations/2026_12_08_700001_create_ops_config_changes_table.php（37 安装时以运行用户跑这一个迁移）。
 */
class Jdy2ConfigChangeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_config_changes'))) {
            $this->app['config']->set('jdy2_config_changes', [
                'enabled' => true,
                'executor_enabled' => false,
                'registry_file' => '/opt/jdy2/bin/config-registry.json',
                'approve_ttl_hours' => 24,
                'second_factor' => ['header' => 'X-Ops-Verify-Token'],
            ]);
        }
    }

    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            Route::get('/ops/config-changes/catalog', [Jdy2ConfigChangeController::class, 'catalog']);
            Route::get('/ops/config-changes', [Jdy2ConfigChangeController::class, 'index']);
            Route::post('/ops/config-changes', [Jdy2ConfigChangeController::class, 'store']);
            Route::get('/ops/config-changes/{id}', [Jdy2ConfigChangeController::class, 'show'])->where('id', '[0-9]{1,18}');
            Route::post('/ops/config-changes/{id}/approve', [Jdy2ConfigChangeController::class, 'approve'])->where('id', '[0-9]{1,18}');
            Route::post('/ops/config-changes/{id}/reject', [Jdy2ConfigChangeController::class, 'reject'])->where('id', '[0-9]{1,18}');
            Route::post('/ops/config-changes/{id}/withdraw', [Jdy2ConfigChangeController::class, 'withdraw'])->where('id', '[0-9]{1,18}');
        });

        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** InjectConfigChangesMenu 追加到 api 组末尾（最内层）。可重复调用（先删再追加）。 */
    public static function place(Router $router): void
    {
        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== InjectConfigChangesMenu::class));
        $api[] = InjectConfigChangesMenu::class;
        $router->middlewareGroup('api', $api);
    }
}
