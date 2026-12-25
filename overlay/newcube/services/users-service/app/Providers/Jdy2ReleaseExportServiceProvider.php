<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2ReleaseExportCodeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** 整包导出的短信验证接口（契约 product/67 §18.9）。bootstrap/providers.php 的一行由 overlay/patches.d/99z-…-release-export.mjs 打上。 */
class Jdy2ReleaseExportServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        Route::middleware('api')->prefix('api/v1/internal/jdy2/release-export')->group(function (): void {
            Route::post('/code', [Jdy2ReleaseExportCodeController::class, 'send']);
            Route::post('/verify', [Jdy2ReleaseExportCodeController::class, 'verify']);
            Route::get('/ready', [Jdy2ReleaseExportCodeController::class, 'ready']);
        });
    }
}
