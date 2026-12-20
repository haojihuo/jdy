<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2CustomerStatsController;
use App\Http\Middleware\Jdy2CustomerStatsToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（W3 客户统计，product/22 §1 W3、admin-plan/A2 §3.5）：datafactory-service 只读统计接口。
 * 由 overlay/patches.d/88-customer-stats.mjs 在 bootstrap/providers.php 注册（+1 行）。
 *
 *  GET /api/v1/internal/customer-stats?company_ids=1,2         批量（≤200）：C0 §3.6 键（流程 / 已发布 / 定时、近 30 天运行与失败、结果表与行数估算）+ 补充键
 *  GET /api/v1/internal/customer-stats/{cid}/inventory          summary + 流程、结果表、数据源元数据；外部连接只给 {connection_id, type}
 *  GET /api/v1/internal/customer-stats/{cid}/flows/{id}         只读画布 kind=df_flow（节点 + 连线；口令 / 连接串 / SQL / 主机 / 账号打码）
 *
 * 控制面在中心库（默认连接），结果表 df_rt_* 在租户库（行数用 information_schema TABLE_ROWS 估算）。
 * 口令：X3 / 契约 23 E4 起只认独立统计口令 X-Customer-Stats-Token（强制验，见 Jdy2CustomerStatsToken）；本服务原有的服务间口令守卫照旧，custops 两把都带。
 * 路由参数不用 flowId 这个名字，免得被 Jdy2DataFactoryServiceGuard 的「数据流归属」分支误用。
 */
class Jdy2CustomerStatsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2CustomerStatsToken::class])->prefix('api/v1/internal/customer-stats')->group(function (): void {
            Route::get('/', [Jdy2CustomerStatsController::class, 'batch']);
            Route::get('/{cid}/inventory', [Jdy2CustomerStatsController::class, 'inventory'])->whereNumber('cid');
            Route::get('/{cid}/flows/{id}', [Jdy2CustomerStatsController::class, 'flow'])->whereNumber('cid')->whereNumber('id');
        });
    }
}
