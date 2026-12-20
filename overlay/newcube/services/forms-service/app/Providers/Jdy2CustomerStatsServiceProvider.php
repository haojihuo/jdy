<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2CustomerStatsController;
use App\Http\Middleware\Jdy2CustomerStatsToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（W3 客户统计，product/22 §1 W3、admin-plan/A2 §3.5、C0 §3.3）：forms-service 只读统计接口。
 * 由 overlay/patches.d/88-customer-stats.mjs 在 bootstrap/providers.php 注册（+1 行）。
 *
 *  GET /api/v1/internal/customer-stats?company_ids=1,2              批量（≤200）：表单数 / 记录数 / 近 30 天 / 最近记录 / Mongo 库大小
 *  GET /api/v1/internal/customer-stats/{cid}/inventory               summary + columns{栏目号: 记录数 / 近 30 天 / 版本数 / 最近记录 / 定义更新时间}
 *  GET /api/v1/internal/customer-stats/{cid}/forms/{colId}/schema    最新发布版字段表（只读；不含默认值、成员范围等）
 *
 * 口令：X3 / 契约 23 E4 起只认独立统计口令 X-Customer-Stats-Token（强制验，见 Jdy2CustomerStatsToken）；本服务原有的服务间口令守卫照旧，custops 两把都带。
 */
class Jdy2CustomerStatsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2CustomerStatsToken::class])->prefix('api/v1/internal/customer-stats')->group(function (): void {
            Route::get('/', [Jdy2CustomerStatsController::class, 'batch']);
            Route::get('/{cid}/inventory', [Jdy2CustomerStatsController::class, 'inventory'])->where('cid', '[0-9]{1,18}');
            Route::get('/{cid}/forms/{colId}/schema', [Jdy2CustomerStatsController::class, 'schema'])->where('cid', '[0-9]{1,18}')->where('colId', '[0-9]{1,18}');
        });
    }
}
