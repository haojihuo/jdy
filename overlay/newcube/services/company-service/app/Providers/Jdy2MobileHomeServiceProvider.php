<?php

namespace App\Providers;

use App\Console\Commands\Jdy2MobileHomeSwitch;
use App\Http\Controllers\Jdy2MobileHomeController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件：手机端产品首页（契约 product/79）。命令在 app/Console/Commands 下会自动登记，这里再写一次只为 CLI 一定找得到。 */
class Jdy2MobileHomeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2MobileHomeSwitch::class]);
        }
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('/mobile-home/state', [Jdy2MobileHomeController::class, 'state']);
            Route::get('/system-apps/{systemAppId}/mobile-home', [Jdy2MobileHomeController::class, 'show'])->whereNumber('systemAppId');
        });
    }
}
