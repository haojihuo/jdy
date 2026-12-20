<?php

namespace App\Providers;

use App\Billing\Catalog;
use App\Billing\Launch\LaunchService;
use App\Billing\Payments\ChannelRegistry;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 一个请求 / 一次命令里共用一份目录缓存
        $this->app->singleton(Catalog::class);
        $this->app->singleton(ChannelRegistry::class);
        $this->app->singleton(LaunchService::class);
        // 统一点数（product/44）：权益换成认得点数的子类（开关 BILLING_POINTS_MODE 关着时行为和父类一样）；价目表一个请求一份缓存
        $this->app->bind(\App\Billing\EntitlementService::class, \App\Billing\Points\PointsEntitlementService::class);
        $this->app->singleton(\App\Billing\Points\PointPrices::class);
    }

    public function boot(): void
    {
        $tooMany = fn () => response()->json(['code' => 'TOO_MANY_REQUESTS', 'message' => '操作太频繁，请稍后再试', 'data' => null], 429);
        RateLimiter::for('billing-api', function (Request $request) use ($tooMany) {
            return Limit::perMinute(300)->by('bl-api:'.(int) $request->attributes->get('company_id', 0).':'.(int) $request->attributes->get('user_id', 0))->response($tooMany);
        });
        // 内部接口：每家企业每分钟上限给得很宽，只防失控的循环
        RateLimiter::for('billing-internal', function (Request $request) use ($tooMany) {
            return Limit::perMinute(6000)->by('bl-int:'.(int) $request->headers->get('X-Company-Id', 0))->response($tooMany);
        });
        // 统一点数的路由单独一个文件（不改 routes/api.php），和 api.php 同样挂在 /api、api 中间件组下
        if (! $this->app->routesAreCached()) {
            \Illuminate\Support\Facades\Route::prefix('api')->middleware('api')->group(base_path('routes/points.php'));
        }
        RateLimiter::for('billing-notify', fn (Request $request) => Limit::perMinute(600)->by('bl-notify:'.$request->ip())->response($tooMany));
    }
}
