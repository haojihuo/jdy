<?php

namespace App\Providers;

use App\Support\Billing\DelegateAttribution;
use Illuminate\Support\ServiceProvider;

/**
 * 委托第二批 W3（F §5 第 19 条）：异步任务的委托计费归属。只做一件事：挂上 DelegateAttribution 的入队 / 开跑钩子。
 * 单独一个 provider，不动 AppServiceProvider（别的包也会改那里）。
 */
class Jdy2DelegateBillingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        DelegateAttribution::register();
    }
}
