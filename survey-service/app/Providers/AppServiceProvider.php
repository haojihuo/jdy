<?php

namespace App\Providers;

use App\Survey\PlatformProbe;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(PlatformProbe::class, fn (): PlatformProbe => new PlatformProbe(
            (string) config('survey.company_url'),
            (int) config('survey.platform_cache_ttl'),
        ));
    }

    public function boot(): void
    {
        // 公开填写接口：按真实客户端 IP 限流（网关 bridge 透传 X-Forwarded-For，trustProxies 已含 127.0.0.1）
        RateLimiter::for('survey-public', function (Request $request) {
            return Limit::perMinute((int) config('survey.public_rate_per_minute'))->by('pub:'.$request->ip());
        });
        // 提交：同一 IP 对同一份问卷每分钟最多 12 份，防脚本灌水。
        // 键里带问卷码：很多人在同一个出口 IP（公司 / 学校网络）下答不同问卷时不互相挤占
        RateLimiter::for('survey-submit', function (Request $request) {
            return Limit::perMinute(12)->by('submit:'.$request->ip().'|'.(string) $request->route('code'));
        });
        // 上传（审计 Z-099）：匿名可达、每次最多 10MB，单独一档更紧的限流
        RateLimiter::for('survey-upload', function (Request $request) {
            return Limit::perMinute((int) config('survey.upload_rate_per_minute'))->by('upload:'.$request->ip().'|'.(string) $request->route('code'));
        });
    }
}
