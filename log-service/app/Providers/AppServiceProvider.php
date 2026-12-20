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
        $tooMany = fn () => response()->json(['code' => 'TOO_MANY_REQUESTS', 'message' => '操作太频繁，请稍后再试', 'data' => null], 429);
        // 写入：按调用方服务名，给得很宽（每批最多 500 条），只防失控的循环
        RateLimiter::for('log-ingest', fn (Request $request) => Limit::perMinute(1200)
            ->by('lg-in:'.(string) $request->attributes->get('log_service', ''))->response($tooMany));
        // 查询：按平台员工
        RateLimiter::for('log-admin', fn (Request $request) => Limit::perMinute(120)
            ->by('lg-adm:'.(int) $request->attributes->get('user_id', 0))->response($tooMany));
    }
}
