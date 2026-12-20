<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2ApprovalColumnNames;
use App\Http\Middleware\Jdy2ApprovalFlowGuard;
use App\Http\Middleware\Jdy2ApprovalKindCount;
use App\Http\Middleware\Jdy2ApprovalStartGuard;
use App\Http\Middleware\Jdy2ApprovalStateScope;
use App\Http\Middleware\Jdy2FormsDesignerSourceGuard;
use App\Http\Middleware\Jdy2FormsInstanceScope;
use App\Http\Middleware\Jdy2RuntimeDefinitionRead;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（审计修复 2026-12，C 包）：网关侧表单 / 审批的守卫都从这里挂上去。
 * 在 bootstrap/providers.php 加一行注册（patches.d/30-forms-workflow.mjs）。
 *
 * 按路径给上游已有的路由追加中间件（追加在路由自己的中间件之后，所以进来时已经过了登录、企业状态、租户库检查）：
 *   /api/v1/forms/instances*                      → Jdy2FormsInstanceScope        Z-018 数据权限按真实栏目算
 *   /api/v1/forms/designer/data-sources*          → Jdy2FormsDesignerSourceGuard  Z-080 数据源接口加应用授权
 *   /api/v1/approval-flows*                       → Jdy2ApprovalFlowGuard         Z-021 审批流模板读写权限
 *   POST /api/v1/approval-runtime/start           → Jdy2ApprovalStartGuard        Z-022 启流不再相信调用方
 *   GET  /api/v1/forms/designer/definitions       → Jdy2RuntimeDefinitionRead     FD8 F-02：运行态按发布授权 / 审批参与人只读定义
 *   GET  /api/v1/approval-runtime/tasks/mine/count → Jdy2ApprovalKindCount        FD8 E03 P2-6：首页三个数字按 kind 真实计数
 *   GET  /api/v1/approval-runtime/instances/by-forms → Jdy2ApprovalStateScope     S06-8：只回本人参与的或数据范围内的单子
 *   GET  /api/v1/approval-runtime/{tasks/mine,instances/mine,instances/{id}} → Jdy2ApprovalColumnNames  本人能看的单据带上栏目名
 *
 * 网关发往 forms / workflow 的请求带服务间口令、透传 Idempotency-Key，都由 A 包的 Jdy2GatewayGuardServiceProvider 统一做，这里不重复。
 *
 * 为什么不改 routes/api.php：那是上游文件，每天会被 git reset 回去，而且归别的工作包管。
 * 按路径追加不动它；上游以后在这些前缀下新增路由也会自动被管到。
 *
 * 配置在 config/jdy2_forms.php（overlay 新增文件，值来自 .env，config:cache 之后照样生效）：
 *   JDY2_FORMS_SCOPE_GUARD=on|off   可选，默认 on；off 只用于排障
 */
class Jdy2FormsGuardServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        /** @var Router $router */
        $router = $this->app->make(Router::class);

        // 上游路由在 RouteServiceProvider 启动时注册，这里等全部启动完再追加
        $this->app->booted(function () use ($router): void {
            foreach ($router->getRoutes() as $route) {
                /** @var RoutingRoute $route */
                $uri = trim($route->uri(), '/');
                if ($uri === 'api/v1/forms/instances' || str_starts_with($uri, 'api/v1/forms/instances/')) {
                    $route->middleware(Jdy2FormsInstanceScope::class);
                } elseif ($uri === 'api/v1/forms/designer/data-sources' || str_starts_with($uri, 'api/v1/forms/designer/data-sources/')) {
                    $route->middleware(Jdy2FormsDesignerSourceGuard::class);
                } elseif ($uri === 'api/v1/approval-flows' || str_starts_with($uri, 'api/v1/approval-flows/')) {
                    $route->middleware(Jdy2ApprovalFlowGuard::class);
                } elseif ($uri === 'api/v1/approval-runtime/start' && in_array('POST', $route->methods(), true)) {
                    $route->middleware(Jdy2ApprovalStartGuard::class);
                } elseif ($uri === 'api/v1/forms/designer/definitions' && in_array('GET', $route->methods(), true)) {
                    $route->middleware(Jdy2RuntimeDefinitionRead::class);
                } elseif ($uri === 'api/v1/approval-runtime/instances/by-forms') {
                    $route->middleware(Jdy2ApprovalStateScope::class);
                } elseif ($uri === 'api/v1/approval-runtime/tasks/mine/count' && in_array('GET', $route->methods(), true)) {
                    $route->middleware(Jdy2ApprovalKindCount::class);
                } elseif (in_array($uri, ['api/v1/approval-runtime/tasks/mine', 'api/v1/approval-runtime/instances/mine', 'api/v1/approval-runtime/instances/{id}'], true)
                    && in_array('GET', $route->methods(), true)) {
                    $route->middleware(Jdy2ApprovalColumnNames::class);
                }
            }
        });
    }
}
