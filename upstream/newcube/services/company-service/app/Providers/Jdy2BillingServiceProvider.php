<?php

namespace App\Providers;

use App\Console\Commands\Jdy2BillingFlush;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：company-service 接 billing。
 * bootstrap/providers.php 加一行注册（patches.d/50-billing-services.mjs）。
 *
 * 拦截点不在这里挂：成员名额、系统数都在上游 Domain 服务里判断（锚点补丁各插一行，逻辑在 App\Jdy2Billing\*）。
 * 这里只保证配置存在、注册补账命令。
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
        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2BillingFlush::class]);
        }
    }
}
