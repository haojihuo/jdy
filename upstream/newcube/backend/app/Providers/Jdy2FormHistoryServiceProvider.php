<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2FormHistoryController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（第四波 Z3 数据修改留痕）：网关的历史查询路由。
 * 在 bootstrap/providers.php 加一行注册（patches.d/99a-form-history.mjs）。
 *
 *   GET /api/v1/forms/instances/history          → Jdy2FormHistoryController@instance
 *   GET /api/v1/forms/instances/history/recent   → Jdy2FormHistoryController@recent
 *
 * 中间件和上游实例接口同一组（登录 → 企业有效 → 租户库就绪）；路径在 forms/instances/ 下，
 * C 包 Jdy2FormsGuardServiceProvider 启动后会自动追加 Jdy2FormsInstanceScope（按定义真实栏目算权限）。
 * 只读接口，不挂 subscription.write.guard。
 */
class Jdy2FormHistoryServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready'])
            ->prefix('api/v1')
            ->group(function (): void {
                Route::get('/forms/instances/history', [Jdy2FormHistoryController::class, 'instance']);
                Route::get('/forms/instances/history/recent', [Jdy2FormHistoryController::class, 'recent']);
            });
    }
}
