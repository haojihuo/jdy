<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2CustomerStatsController;
use App\Http\Middleware\Jdy2CustomerStatsToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（W3 客户统计，product/22 §1 W3、admin-plan/A2 §3.5、C0 §3.1）：company-service 只读统计接口。
 * 由 overlay/patches.d/88-customer-stats.mjs 在 bootstrap/providers.php 注册（+1 行）。
 *
 *  GET /api/v1/internal/customer-stats/companies?after_id=0&limit=200   企业名单（custops 夜间快照的名单来源，按 id 游标分页）
 *  GET /api/v1/internal/customer-stats?company_ids=1,2                   批量（≤200）：系统 / 栏目 / 成员 / 部门 / 仪表盘 / 聚合 / 二维码 / 消息任务 / 租户库大小
 *  GET /api/v1/internal/customer-stats/{cid}/inventory                    系统 → 栏目（平铺，带 parent_id）+ 二维码 / 消息任务计数
 *  GET /api/v1/internal/customer-stats/{cid}/columns/{colId}              仪表盘 / 聚合栏目的定义（只读；其他 node_type 404）
 *
 * 口令：X3 / 契约 23 E4 起只认独立统计口令 X-Customer-Stats-Token（强制验，见 Jdy2CustomerStatsToken）；本服务原有的服务间口令守卫照旧，custops 两把都带。
 */
class Jdy2CustomerStatsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2CustomerStatsToken::class])->prefix('api/v1/internal/customer-stats')->group(function (): void {
            Route::get('/', [Jdy2CustomerStatsController::class, 'batch']);
            Route::get('/companies', [Jdy2CustomerStatsController::class, 'companies']);
            Route::get('/{cid}/inventory', [Jdy2CustomerStatsController::class, 'inventory'])->where('cid', '[0-9]{1,18}');
            Route::get('/{cid}/columns/{colId}', [Jdy2CustomerStatsController::class, 'column'])->where('cid', '[0-9]{1,18}')->where('colId', '[0-9]{1,18}');
        });
    }
}
