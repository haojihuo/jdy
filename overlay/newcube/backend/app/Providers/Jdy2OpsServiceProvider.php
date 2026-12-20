<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\OpsBridgeController;
use App\Http\Middleware\InjectOpsStaffMenu;
use App\Http\Middleware\Jdy2AuthenticateWithUsersServiceToken;
use App\Http\Middleware\Jdy2OpsPerm;
use App\Http\Middleware\Jdy2PlatformRouteGuard;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 平台后台 Y1：平台员工与权限（overlay 新增文件；契约 product/24 F1–F5，发布稿 product/admin-handoff/Y1-权限点.md）。
 * 由 AiBridgeServiceProvider::register() 带起（同 W2 / W4 / X2，不加 providers.php 锚点）。
 *
 *  1. 中间件 ops.perm（Jdy2OpsPerm）：挂进 api 组；booted 里写进 Router::$middlewarePriority，紧跟在 Jdy2PlatformRouteGuard 后面
 *     （它要读守卫写的 jdy2_ops_rule_perm，又要在各业务控制器之前）。路由也可以单独声明 ->middleware('ops.perm:<点>')。
 *  2. 转发：ANY /api/v1/ops/{me|2fa|staff|roles|permissions|sod|scopes}/{path?} → ops-service（OpsBridgeController）。
 *  3. 菜单「员工与角色」（InjectOpsStaffMenu）：booted 里追加到 api 组末尾 = 最内层（先注入、后分组）；
 *     F5 菜单过滤在 Jdy2PlatformMenuGrouper 里分组之前调 Jdy2OpsMenuFilter（只在 on 模式）。
 * 配置：config/jdy2_ops.php（ATOMIC_OPS_URL / OPS_GATEWAY_TOKEN / OPS_VERIFY_SECRET / JDY2_OPS_RBAC_ENFORCE / JDY2_OPS_STEPUP_ENFORCE …）、
 *       config/jdy2_ops_perm.php（路由 → 权限点）。
 */
class Jdy2OpsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_ops'))) {
            $this->app['config']->set('jdy2_ops', [
                'url' => (string) env('ATOMIC_OPS_URL', 'http://127.0.0.1:9222'),
                'gateway_token' => (string) env('OPS_GATEWAY_TOKEN', ''),
                'verify_secret' => (string) env('OPS_VERIFY_SECRET', ''),
                'verify_header' => 'X-Ops-Verify-Token',
                'enforce' => 'shadow',
                'stepup_enforce' => 'shadow',
                'cache_ttl' => 30,
                'timeout' => 3,
                'ui_enabled' => true,
                'staff_map' => '/opt/jdy2/run/ops/staff-map.json',
            ]);
        }
        if (! is_array($this->app['config']->get('jdy2_ops_perm'))) {
            $this->app['config']->set('jdy2_ops_perm', ['routes' => [], 'platform_prefixes' => [], 'stepup_perms' => []]);
        }
    }

    public function boot(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->aliasMiddleware('ops.perm', Jdy2OpsPerm::class);
        Route::pushMiddlewareToGroup('api', Jdy2OpsPerm::class);

        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            Route::any('/ops/{section}/{path?}', [OpsBridgeController::class, 'forward'])
                ->where('section', OpsBridgeController::SECTIONS)->where('path', '.*');
        });

        $this->app->booted(function (): void {
            self::place($this->app->make(Router::class));
        });
    }

    /** 优先级：Jdy2OpsPerm 紧跟 Jdy2PlatformRouteGuard；InjectOpsStaffMenu 放 api 组末尾。可重复调用。 */
    public static function place(Router $router): void
    {
        $priority = array_values(array_filter($router->middlewarePriority, static fn ($m): bool => $m !== Jdy2OpsPerm::class));
        $at = array_search(Jdy2PlatformRouteGuard::class, $priority, true);
        if ($at === false) {
            $at = array_search(Jdy2AuthenticateWithUsersServiceToken::class, $priority, true);
        }
        if ($at === false) {
            $priority[] = Jdy2OpsPerm::class;
        } else {
            array_splice($priority, (int) $at + 1, 0, [Jdy2OpsPerm::class]);
        }
        $router->middlewarePriority = $priority;

        $groups = $router->getMiddlewareGroups();
        $api = array_values(array_filter($groups['api'] ?? [], static fn ($m): bool => $m !== InjectOpsStaffMenu::class));
        if (! in_array(Jdy2OpsPerm::class, $api, true)) {
            $api[] = Jdy2OpsPerm::class;
        }
        $api[] = InjectOpsStaffMenu::class;
        $router->middlewareGroup('api', $api);
    }
}
