<?php

namespace App\Providers;

use App\Console\Commands\Jdy2BillingFlush;
use App\Http\Middleware\Jdy2BillingReportQuota;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：company-service 接 billing。
 * bootstrap/providers.php 加一行注册（patches.d/50-billing-services.mjs）。
 *
 * 成员名额、系统数在上游 Domain 服务里判断（锚点补丁各插一行，逻辑在 App\Jdy2Billing\*），不在这里挂。
 * 报表张数：启动完按路径给已有路由追加 Jdy2BillingReportQuota（做法同 forms-service），不改 routes/api.php。
 */
class Jdy2BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // overlay 只叠了一半、config/jdy2_billing.php 没到位时：token 为空 = 没配置，一切回落上游
        if (! is_array($this->app['config']->get('jdy2_billing'))) {
            $this->app['config']->set('jdy2_billing', ['enabled' => false]);
        }
    }

    public function boot(): void
    {
        $this->app->booted(function (): void {
            foreach ($this->app->make(Router::class)->getRoutes() as $route) {
                if (in_array('POST', $route->methods(), true) && in_array(trim($route->uri(), '/'), Jdy2BillingReportQuota::URIS, true)) {
                    $route->middleware(Jdy2BillingReportQuota::class);
                }
            }
        });

        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2BillingFlush::class]);
        }
    }
}
