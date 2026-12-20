<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2NotifySmsController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（合作伙伴 I 包）：users-service 的内部通知短信接口（契约 product/13 §6.5、Z16）。
 * bootstrap/providers.php 的一行注册由 overlay/patches.d/51-partner-users.mjs 打上；其余不动上游文件。
 */
class Jdy2NotifySmsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_notify_sms'))) {
            $this->app['config']->set('jdy2_notify_sms', ['token' => '', 'templates' => []]);
        }
    }

    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::post('/internal/jdy2/notify-sms', [Jdy2NotifySmsController::class, 'send']);
        });
    }
}
