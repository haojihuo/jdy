<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2MobileHomeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件：手机端产品首页（契约 product/79） */
class Jdy2MobileHomeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready'])->prefix('api/v1')->group(function (): void {
            Route::get('/mobile-home/state', [Jdy2MobileHomeController::class, 'state']);
            Route::get('/system-apps/{systemAppId}/mobile-home', [Jdy2MobileHomeController::class, 'show'])->whereNumber('systemAppId');
            Route::get('/system-apps/{systemAppId}/columns/{columnId}/mobile-sources', [Jdy2MobileHomeController::class, 'sources'])
                ->whereNumber('systemAppId')->whereNumber('columnId');
        });
    }
}
