<?php

namespace App\Providers;

use App\Console\Commands\Jdy2BillingFlush;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：datafactory-service 接 billing。
 * bootstrap/providers.php 加一行注册（patches.d/50-billing-services.mjs）。
 * 拦截点在上游 Service 里（锚点各插一行，逻辑在 App\Jdy2Billing\DataFactoryQuota）；这里只保证配置存在、注册补账命令。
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
        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2BillingFlush::class]);
        }
    }
}
