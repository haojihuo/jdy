<?php

namespace App\Providers;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** 到期与数据释放（契约 product/67）：只挂自己的路由文件，不改 routes/api.php。 */
class ReleaseServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (! $this->app->routesAreCached()) {
            Route::prefix('api')->middleware('api')->group(base_path('routes/release.php'));
        }
    }
}
