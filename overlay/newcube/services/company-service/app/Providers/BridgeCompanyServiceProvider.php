<?php

namespace App\Providers;

use App\Http\Controllers\BridgeCompanyController;
use App\Http\Controllers\PlanCenterUsageController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 给 company-service 的 overlay 新增文件：只负责注册内部路由（控制器同为 overlay 新增）。
 *  - GET /api/v1/internal/bridge/companies      → BridgeCompanyController@index（身份桥 bridge-service）
 *  - GET /api/v1/internal/plan-center/usage     → PlanCenterUsageController@show（套餐中心用量）
 *
 * 只在 providers.php 加一行锚点（patch-upstream.mjs），不改上游任何类。
 * 路由动作必须指向独立控制器，不能用 Provider 自己的方法（容器会把 Provider 当控制器实例化 → 500）。
 */
class BridgeCompanyServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('/internal/bridge/companies', [BridgeCompanyController::class, 'index']);
            Route::get('/internal/plan-center/usage', [PlanCenterUsageController::class, 'show']);
        });
    }
}
