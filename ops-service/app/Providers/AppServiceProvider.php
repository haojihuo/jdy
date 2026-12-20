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
        // 平台端按操作人限流；2FA 换凭证另有更紧的一档（防爆破，另有连续错 5 次锁 15 分钟）
        RateLimiter::for('ops-api', fn (Request $r) => Limit::perMinute((int) config('ops.rate_per_minute', 240))
            ->by('u:'.$r->headers->get('X-User-Id', $r->ip())));
        RateLimiter::for('ops-2fa', fn (Request $r) => Limit::perMinute(10)->by('2fa:'.$r->headers->get('X-User-Id', $r->ip())));
        // 内部接口（网关每个平台请求都可能问一次 resolve；有 30 秒缓存）
        RateLimiter::for('ops-internal', fn (Request $r) => Limit::perMinute(6000)->by('i:'.$r->ip()));
    }
}
