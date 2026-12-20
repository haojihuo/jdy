<?php

namespace App\Providers;

use App\Console\Commands\Jdy2BillingFlush;
use App\Console\Commands\Jdy2BillingStockReport;
use App\Http\Middleware\Jdy2BillingFormsQuota;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：forms-service 接 billing。
 * bootstrap/providers.php 加一行注册（patches.d/50-billing-services.mjs），其余不动上游文件。
 *
 *   POST /api/v1/forms/instances、POST /api/v1/forms/designer/definitions 追加 Jdy2BillingFormsQuota；
 *   命令 jdy2:billing-flush（补账）、jdy2:billing-stock-report（每晚上报记录数）。
 * 做法同 Jdy2FormsGuardServiceProvider：启动完按路径给已有路由追加中间件，不改 routes/api.php。
 */
class Jdy2BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_billing'))) {
            $this->app['config']->set('jdy2_billing', ['enabled' => false]);
        }
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            /** @var Router $router */
            $router = $this->app->make(Router::class);
            foreach ($router->getRoutes() as $route) {
                /** @var RoutingRoute $route */
                $uri = trim($route->uri(), '/');
                if (in_array($uri, ['api/v1/forms/instances', 'api/v1/forms/designer/definitions'], true)
                    && in_array('POST', $route->methods(), true)) {
                    $route->middleware(Jdy2BillingFormsQuota::class);
                }
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2BillingFlush::class, Jdy2BillingStockReport::class]);
        }
    }
}
