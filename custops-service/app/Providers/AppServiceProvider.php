<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
    }

    public function boot(): void
    {
        // 平台端：按操作人限流（每个详情页签都会扇出到十几个服务，额度给得不大）
        RateLimiter::for('custops-api', fn (Request $r) => Limit::perMinute((int) config('custops.rate_per_minute', 240))
            ->by('u:'.$r->attributes->get('user_id', $r->ip())));
    }
}
