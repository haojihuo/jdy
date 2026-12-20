<?php

namespace App\Providers;

use App\Http\Controllers\BridgeProvisionController;
use App\Http\Controllers\BridgeTokenController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 身份桥（jdy2/bridge-service）给 users-service 的 overlay 新增文件：只负责注册内部路由
 * POST /api/v1/internal/bridge/issue-token → BridgeTokenController@issueToken（同为 overlay 新增）。
 *
 * 只在 providers.php 加一行锚点（patch-upstream.mjs），不改上游任何类。
 * 注意：路由动作必须指向独立控制器，不能用 Provider 自己的方法（容器会把 Provider 当控制器实例化，构造需要 $app → 500）。
 */
class BridgeTokenServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::post('/internal/bridge/issue-token', [BridgeTokenController::class, 'issueToken']);
            // 契约 v1.1 §4b provision：为机构负责人建号 + 建企业（复用上游 CreateEnterpriseService）
            Route::post('/internal/bridge/provision-enterprise', [BridgeProvisionController::class, 'provisionEnterprise']);
        });
    }
}
