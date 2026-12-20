<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2CustomerStatsController;
use App\Http\Middleware\Jdy2CustomerStatsToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（W3 客户统计，product/22 §1 W3、admin-plan/A2 §3.5）：workflow-service 只读统计接口。
 * 由 overlay/patches.d/88-customer-stats.mjs 在 bootstrap/providers.php 注册（+1 行）。
 *
 *  GET /api/v1/internal/customer-stats?company_ids=1,2         批量（≤200）：flows / instances_total / instances_30d / todo_open（C0 §3.4）
 *  GET /api/v1/internal/customer-stats/{cid}/inventory          summary + columns{栏目号: 流程版本数 / 实例数 / 最近修改}（不含 flow_json）
 *  GET /api/v1/internal/customer-stats/{cid}/flows/{colId}      只读流程图 kind=flow（启用版本，否则最新版本；密钥字段打码）
 *
 * 口令：X3 / 契约 23 E4 起只认独立统计口令 X-Customer-Stats-Token（强制验，见 Jdy2CustomerStatsToken）；本服务原有的服务间口令守卫照旧，custops 两把都带。审批表恒按系统分表 system_<app>_approval_*，懒建，表不在按 0。
 */
class Jdy2CustomerStatsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2CustomerStatsToken::class])->prefix('api/v1/internal/customer-stats')->group(function (): void {
            Route::get('/', [Jdy2CustomerStatsController::class, 'batch']);
            Route::get('/{cid}/inventory', [Jdy2CustomerStatsController::class, 'inventory'])->whereNumber('cid');
            Route::get('/{cid}/flows/{colId}', [Jdy2CustomerStatsController::class, 'flow'])->whereNumber('cid')->whereNumber('colId');
        });
    }
}
