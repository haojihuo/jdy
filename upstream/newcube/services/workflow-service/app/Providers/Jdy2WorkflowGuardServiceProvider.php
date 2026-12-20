<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2ApprovalParticipationController;
use App\Http\Middleware\Jdy2ApprovalFlowSaveGuard;
use App\Http\Middleware\Jdy2ApprovalKindCount;
use App\Http\Middleware\Jdy2ApprovalListGuard;
use App\Http\Middleware\Jdy2InternalCallerGuard;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（审计修复 2026-12，C 包）：workflow-service 这一侧的守卫都从这里挂上去。
 * 只在 bootstrap/providers.php 加一行（patches.d/30-forms-workflow.mjs）。
 *
 * 挂了什么：
 *   - 所有 /api/* 路由：Jdy2InternalCallerGuard（服务间口令，受 INTERNAL_TOKEN_ENFORCE 控制）—— Z-044
 *   - POST /api/v1/approval-flows、/approval-flows/versions：Jdy2ApprovalFlowSaveGuard（串行 + 可选版本校验）—— Z-186
 *   - GET /api/v1/approval-runtime/tasks/mine、/tasks/mine/count、/instances/mine：Jdy2ApprovalListGuard
 *     （system_ids 上限、可选分页、可选去掉 form_data）—— Z-130
 *
 *   - FD8：GET /api/v1/approval-runtime/tasks/mine/count?kind=initiated|done|cc → Jdy2ApprovalKindCount（首页真实条数）
 *   - FD8：只读内部入口 GET /api/v1/internal/jdy2/approval/participation（网关判断审批参与人能否只读表单结构，
 *     见 Jdy2ApprovalParticipationController；在 api 组里，同样过 Jdy2InternalCallerGuard）
 *
 * 启流加锁、建表前核对应用存在（Z-087、Z-114）是在 ApprovalRuntimeService 里插的两行调用，实现在 App\Jdy2\RuntimeGuard。
 *
 * 为什么用「启动后按路径给路由追加中间件」而不是改 routes/api.php：见 forms-service 的 Jdy2FormsGuardServiceProvider。
 */
class Jdy2WorkflowGuardServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $router->pushMiddlewareToGroup('api', Jdy2InternalCallerGuard::class);

        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('/internal/jdy2/approval/participation', [Jdy2ApprovalParticipationController::class, 'show']);
        });

        $this->app->booted(function () use ($router): void {
            foreach ($router->getRoutes() as $route) {
                /** @var RoutingRoute $route */
                $uri = trim($route->uri(), '/');
                $methods = $route->methods();
                if (in_array('POST', $methods, true)
                    && in_array($uri, ['api/v1/approval-flows', 'api/v1/approval-flows/versions'], true)) {
                    $route->middleware(Jdy2ApprovalFlowSaveGuard::class);
                }
                if (in_array('GET', $methods, true) && in_array($uri, [
                    'api/v1/approval-runtime/tasks/mine',
                    'api/v1/approval-runtime/tasks/mine/count',
                    'api/v1/approval-runtime/instances/mine',
                ], true)) {
                    $route->middleware(Jdy2ApprovalListGuard::class);
                }
                // FD8 E03 P2-6：首页三个数字按 kind 真实计数（不带 kind 原样走上游待办计数）
                if (in_array('GET', $methods, true) && $uri === 'api/v1/approval-runtime/tasks/mine/count') {
                    $route->middleware(Jdy2ApprovalKindCount::class);
                }
            }
        });
    }
}
