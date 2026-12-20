<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2FormShareAdminController;
use App\Http\Controllers\Api\V1\Jdy2FormSharePublicController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（G5，缺口第 7 项）：表单分享链接。在 bootstrap/providers.php 加一行注册。
 *   管理：登录 + 企业有效 + 租户库就绪（写操作再加套餐只读守卫），权限在控制器里按「能搭建这个应用」判。
 *   匿名：只挂 api 组（不登录），限流在控制器里做。
 */
class Jdy2FormShareServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready', 'subscription.write.guard'])
            ->prefix('api/v1')->group(function (): void {
                Route::get('/system-apps/{systemAppId}/columns/{columnId}/form-shares', [Jdy2FormShareAdminController::class, 'index'])
                    ->whereNumber('systemAppId')->whereNumber('columnId');
                Route::post('/system-apps/{systemAppId}/columns/{columnId}/form-shares', [Jdy2FormShareAdminController::class, 'store'])
                    ->whereNumber('systemAppId')->whereNumber('columnId');
                Route::patch('/form-shares/{id}', [Jdy2FormShareAdminController::class, 'update'])->whereNumber('id');
                Route::delete('/form-shares/{id}', [Jdy2FormShareAdminController::class, 'destroy'])->whereNumber('id');
            });

        Route::middleware(['api'])->prefix('api/v1')->group(function (): void {
            Route::get('/public/form-share/{token}', [Jdy2FormSharePublicController::class, 'show'])
                ->where('token', '[A-Za-z0-9_-]{1,64}');
            Route::post('/public/form-share/{token}/submit', [Jdy2FormSharePublicController::class, 'submit'])
                ->where('token', '[A-Za-z0-9_-]{1,64}');
        });
    }
}
