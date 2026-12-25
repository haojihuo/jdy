<?php

namespace App\SiteDomain;

use App\SiteDomain\Console\LiveCheck;
use App\SiteDomain\Console\Tick;
use App\SiteDomain\Dns\DnsClient;
use App\SiteDomain\Dns\WireDnsClient;
use App\SiteDomain\Http\OriginController;
use App\SiteDomain\Services\PlatformSite;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 官网自有域名与 CDN（契约 product/51）。AppServiceProvider 按 app/Site*\/Site*ServiceProvider.php 自动注册。
 * 总开关 SITE_CUSTOM_DOMAIN_ENABLED 缺省关：关着时接口能看不能加，定时任务什么都不做。
 */
class SiteDomainServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/config.php', 'site_domain');
        $this->app->bind(DnsClient::class, WireDnsClient::class);
        $this->app->tag([PlatformSite::class], 'site.publish_guards');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/Database/migrations');
        if (! $this->app->routesAreCached()) {
            Route::prefix('site-api/v1/origin')->middleware(['site.public'])->group(static function (): void {
                Route::post('leads', [OriginController::class, 'leads']);
                Route::post('visit', [OriginController::class, 'visit']);
            });
        }
        if ($this->app->runningInConsole()) {
            $this->commands([Tick::class, LiveCheck::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                if (config('site_domain.enabled')) {
                    $schedule->command('site-domain:tick')->everyMinute()->withoutOverlapping(15)->runInBackground();
                }
            });
        }
    }
}
