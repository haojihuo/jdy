<?php

namespace App\Providers;

use App\Billing\AlertService;
use App\Billing\EntitlementService;
use App\Billing\Release\ReleaseAlertService;
use App\Billing\Release\ReleaseEntitlementService;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** 到期缓冲与数据释放（契约 product/67）。只在 bootstrap/providers.php 里排在 AppServiceProvider 后面加一行，不改其他已有文件。 */
class ReleaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (is_file($pkg = dirname(base_path()).'/packages/jdy-release/load.php')) {
            require_once $pkg;
        }
        $this->app->bind(EntitlementService::class, ReleaseEntitlementService::class);
        $this->app->bind(AlertService::class, ReleaseAlertService::class);
    }

    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            Route::prefix('api')->middleware('api')->group(base_path('routes/release.php'));
        }
    }
}
