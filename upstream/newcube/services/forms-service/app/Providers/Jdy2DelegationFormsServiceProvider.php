<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2DelegationInstancesController;
use App\Http\Middleware\Jdy2RequirePartnerToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（合作伙伴 F 包）：数据维护委托的回滚入口（调用方只有 partner-service）。
 *   POST /api/v1/internal/jdy2/instances/restore      撤销「删除」：软删的记录恢复
 *   POST /api/v1/internal/jdy2/instances/revert       撤销「修改」：用前镜像再存一次（带版本校验，之后被别人改过就跳过）
 *   POST /api/v1/internal/jdy2/instances/soft-delete  撤销「新增」：软删（之后被别人改过就跳过）
 * providers.php 的注册行由 overlay/patches.d/55-partner-delegation.mjs 打上。
 */
class Jdy2DelegationFormsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2RequirePartnerToken::class])->prefix('api/v1')->group(function (): void {
            Route::post('/internal/jdy2/instances/restore', [Jdy2DelegationInstancesController::class, 'restore']);
            Route::post('/internal/jdy2/instances/revert', [Jdy2DelegationInstancesController::class, 'revert']);
            Route::post('/internal/jdy2/instances/soft-delete', [Jdy2DelegationInstancesController::class, 'softDelete']);
        });
    }
}
