<?php

namespace App\Providers;

use App\Console\Commands\Jdy2BillingFlush;
use App\Http\Controllers\Jdy2ExternalSourceController;
use App\Http\Middleware\Jdy2BillingExternalSource;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：datafactory-service 接 billing。
 * bootstrap/providers.php 加一行注册（patches.d/50-billing-services.mjs）。
 * 外部数据源（连接数据库、上传文件）：启动完按路径给已有路由追加 Jdy2BillingExternalSource，不改 routes/api.php；换代码后要重建路由缓存。
 * 其余拦截点在上游 Service 里（锚点各插一行，逻辑在 App\Jdy2Billing\DataFactoryQuota）；这里只保证配置存在、注册补账命令。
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
        // 页面用：这家企业能不能新建外部数据源
        Route::middleware(['api', 'ensure.default.company.id.header'])->prefix('api/v1')
            ->get('/connections/access', Jdy2ExternalSourceController::class);
        $this->app->booted(function (): void {
            foreach ($this->app->make(Router::class)->getRoutes() as $route) {
                if (in_array('POST', $route->methods(), true) && in_array(trim($route->uri(), '/'), Jdy2BillingExternalSource::URIS, true)) {
                    $route->middleware(Jdy2BillingExternalSource::class);
                }
            }
        });
        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2BillingFlush::class]);
        }
    }
}
