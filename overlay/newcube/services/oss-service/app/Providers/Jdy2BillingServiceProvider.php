<?php

namespace App\Providers;

use App\Console\Commands\Jdy2BillingFlush;
use App\Console\Commands\Jdy2BillingStockReport;
use App\Http\Middleware\Jdy2BillingOssQuota;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：oss-service 接 billing。
 * bootstrap/providers.php 加一行注册（patches.d/50-billing-services.mjs），其余不动上游文件。
 *
 *   POST /api/v1/oss/files 追加 Jdy2BillingOssQuota（单文件、总存储）；
 *   命令 jdy2:billing-flush、jdy2:billing-stock-report（每晚上报存储占用）。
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
                if (trim($route->uri(), '/') === 'api/v1/oss/files' && in_array('POST', $route->methods(), true)) {
                    $route->middleware(Jdy2BillingOssQuota::class);
                }
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2BillingFlush::class, Jdy2BillingStockReport::class]);
        }
    }
}
