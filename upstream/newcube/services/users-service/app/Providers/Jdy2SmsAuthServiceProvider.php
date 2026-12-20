<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2SmsAuthController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（SL 包）：短信验证码登录 / 短信找回密码。
 * bootstrap/providers.php 的一行注册由 overlay/patches.d/27-sms-auth.mjs 打上；其余不动上游文件。
 *
 * 另外一件事（审计 Z-001 的补强）：这两个功能只要打开任何一个，就等于把「凭短信验证码进账号」的公开入口开了，
 * 这时 SMS_FIXED_CODE 无论环境、驱动如何一律作废（也包括上游 register / reset-password 那条链路）。
 * 本包自己的链路本来就不读固定码（SmsAuthService 自己 random_int 生成）。
 */
class Jdy2SmsAuthServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_sms_auth'))) {
            $this->app['config']->set('jdy2_sms_auth', ['login_enabled' => false, 'reset_enabled' => false, 'register_enabled' => false]);
        }
    }

    public function boot(): void
    {
        if ((bool) config('jdy2_sms_auth.login_enabled', false) || (bool) config('jdy2_sms_auth.reset_enabled', false)
            || (bool) config('jdy2_sms_auth.register_enabled', false)) {
            config(['sms.fixed_code' => null]);
        }

        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('/auth/sms/options', [Jdy2SmsAuthController::class, 'options']);
            Route::post('/auth/sms/code', [Jdy2SmsAuthController::class, 'code']);
            Route::post('/auth/sms/companies', [Jdy2SmsAuthController::class, 'companies']);
            Route::post('/auth/sms/login', [Jdy2SmsAuthController::class, 'login']);
            Route::post('/auth/sms/reset-password', [Jdy2SmsAuthController::class, 'resetPassword']);
            Route::post('/auth/sms/register', [Jdy2SmsAuthController::class, 'register']); // PR2 包：短信注册
        });
    }
}
