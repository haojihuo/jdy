<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2SmsAuthController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（SL 包）：注册短信验证码登录 / 短信找回密码的 5 条公开路由。
 * bootstrap/providers.php 的一行注册由 overlay/patches.d/27-sms-auth.mjs 打上。
 *
 * 只挂 api 组（与上游 /auth/login 等公开入口一样不鉴权）。路径都是新的，不覆盖上游 /auth/sms/send、/auth/reset-password：
 * 那两条仍归 AUTH_PUBLIC_SMS_FLOWS 管（建议保持 off，上游的找回密码会回「手机号未注册」，泄露是否注册）。
 */
class Jdy2SmsAuthServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api'])->prefix('api/v1')->group(function (): void {
            Route::get('/auth/sms/options', [Jdy2SmsAuthController::class, 'options']);
            Route::post('/auth/sms/code', [Jdy2SmsAuthController::class, 'code']);
            Route::post('/auth/sms/companies', [Jdy2SmsAuthController::class, 'companies']);
            Route::post('/auth/sms/login', [Jdy2SmsAuthController::class, 'login']);
            Route::post('/auth/sms/reset-password', [Jdy2SmsAuthController::class, 'resetPassword']);
            Route::post('/auth/sms/register', [Jdy2SmsAuthController::class, 'register']); // PR2 包：短信注册
        });
    }
}
