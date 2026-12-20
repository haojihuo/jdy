<?php

namespace App\Providers;

use App\Console\Commands\Jdy2FlowDeadlinesCommand;
use App\Http\Controllers\Jdy2FlowRemindController;
use App\Http\Middleware\Jdy2FlowKindTap;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（需求 4 流转设置，product/47）。由 patches.d/99z-zzz-r4-flow.mjs 在 bootstrap/providers.php 注册。
 *
 *   - POST /api/v1/approval-runtime/instances/{id}/remind：发起人提醒（网关同名路由转过来）
 *   - GET  /api/v1/approval-runtime/tasks/mine：追加 Jdy2FlowKindTap，每行补 node_kind 和催办信息
 *   - 命令 jdy2:flow-deadlines
 */
class Jdy2FlowKindsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::post('/approval-runtime/instances/{id}/remind', [Jdy2FlowRemindController::class, 'remind'])->whereNumber('id');
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2FlowDeadlinesCommand::class]);
        }

        /** @var Router $router */
        $router = $this->app->make(Router::class);
        $this->app->booted(function () use ($router): void {
            foreach ($router->getRoutes() as $route) {
                /** @var RoutingRoute $route */
                if (in_array('GET', $route->methods(), true) && trim($route->uri(), '/') === 'api/v1/approval-runtime/tasks/mine') {
                    $route->middleware(Jdy2FlowKindTap::class);
                }
            }
        });
    }
}
