<?php

namespace App\Providers;

use App\Console\Commands\Jdy2BillingFlush;
use App\Domain\Auth\SmsSender;
use App\Jdy2Billing\MeteredSmsSender;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（套餐钱包 C 包）：users-service 接 billing。
 * bootstrap/providers.php 加一行注册（patches.d/50-billing-services.mjs），其余不动上游文件。
 *
 *   SmsSender 绑定外面包一层 MeteredSmsSender（发出去之后按条记 sms 用量）；
 *   命令 jdy2:billing-flush（补账）。
 */
class Jdy2BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_billing'))) {
            $this->app['config']->set('jdy2_billing', ['enabled' => false]);
        }

        // AppServiceProvider::register 里 bind 了 SmsSender；extend 对之后注册的 bind 同样生效（容器在解析时套用）
        $this->app->extend(SmsSender::class, static function (SmsSender $sender): SmsSender {
            return $sender instanceof MeteredSmsSender ? $sender : new MeteredSmsSender($sender);
        });
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2BillingFlush::class]);
        }
    }
}
