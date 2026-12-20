<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\PlanCenterBridgeController;
use App\Http\Middleware\AuthenticateWithUsersServiceToken;
use App\Http\Middleware\EnforceBridgePlanLock;
use App\Http\Middleware\InjectPlanCenterMenu;
use App\Http\Middleware\RestrictPlatformPlanWrites;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 企业侧「套餐中心」（overlay 新增文件）。由 AiBridgeServiceProvider::register() 顺带注册，providers.php 不加新锚点。
 *
 *  1. GET /api/v1/plan-center/overview   企业所有成员可看的只读套餐视图（见 PlanCenterBridgeController）。
 *  2. GET /api/v1/users/menu             响应里追加一级菜单「套餐中心」。
 *  3. 契约 v1.2 §4.5 TENANT_PLAN 执行侧（EnforceBridgePlanLock）：已绑定普惠智巡且被锁定的企业写请求 403、订阅快照改写为只读；
 *     已绑定的企业在套餐中心不再展示津点云的售卖入口（「套餐由普惠智巡统一管理」）。
 *  4. RestrictPlatformPlanWrites：/api/v1/plans* 的增删改只允许平台企业（上游只查「当前企业超管」，任何企业超管都能改平台套餐）。
 *
 * 不挂 ensure.company.active：套餐过期 / 冻结的企业正需要来这里看状态。
 *
 * 配置来自 .env：
 *   PLAN_CENTER_MENU_INJECT=true
 *   PLAN_CENTER_CONTACT=升级请联系客户经理：400-xxx-xxxx      （页面「联系升级」弹窗里展示，留空则显示通用提示）
 *   ATOMIC_BRIDGE_URL=http://127.0.0.1:9216                 （身份桥；apply-overlay.sh 从 jdy2.conf 写入）
 *   BRIDGE_INTERNAL_TOKEN=…                                  （与 bridge-service 同一把内部口令）
 *   BRIDGE_PLAN_LOCK_ENFORCE=true                            （false = 只在套餐中心展示，不做只读拦截）
 */
class PlanCenterBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 值来自 config/jdy2_bridge.php（那里读 .env）；这里只并进 config('atomic.*')，config:cache 之后照样生效
        \App\Support\Jdy2\BridgeConfig::mergeIntoAtomic($this->app, [
            'plan_center_menu_inject' => true,
            'plan_center_contact' => '',
            'bridge_url' => '',
            'bridge_internal_token' => '',
            'bridge_plan_lock_enforce' => true,
        ]);
    }

    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            Route::get('/plan-center/overview', [PlanCenterBridgeController::class, 'overview']);
        });

        if ((bool) config('atomic.plan_center_menu_inject')) {
            // prepend = 最外层，响应最后经过它，问卷 / 写死系统等注入的菜单都已在列表里，套餐中心才能排到最后
            Route::prependMiddlewareToGroup('api', InjectPlanCenterMenu::class);
        }

        // 挂到 api 组末尾；再把「users.service.token.auth → 守卫」追加进 Router 的 middlewarePriority，
        // 排序后鉴权中间件会被提到守卫之前，守卫进来时 request->attributes 已有 company_id（不改上游 routes / bootstrap）。
        // 注意：只能改 Router 的数组，不能走 Kernel::appendToMiddlewarePriority —— 那会把 Kernel 的中间件组整个同步回 Router，
        // 把本文件和问卷 / 写死系统 Provider 用 Route::*MiddlewareToGroup 加进去的中间件全部冲掉。
        $guards = [RestrictPlatformPlanWrites::class];
        if ((bool) config('atomic.bridge_plan_lock_enforce') && config('atomic.bridge_url') !== '' && config('atomic.bridge_internal_token') !== '') {
            $guards[] = EnforceBridgePlanLock::class;
        }
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        if (! in_array(AuthenticateWithUsersServiceToken::class, $router->middlewarePriority, true)) {
            $router->middlewarePriority[] = AuthenticateWithUsersServiceToken::class;
        }
        foreach ($guards as $mw) {
            Route::pushMiddlewareToGroup('api', $mw);
            if (! in_array($mw, $router->middlewarePriority, true)) {
                $router->middlewarePriority[] = $mw;
            }
        }
    }
}
