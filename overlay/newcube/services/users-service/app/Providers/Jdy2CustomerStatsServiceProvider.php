<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2CustomerStatsController;
use App\Http\Middleware\Jdy2CustomerStatsToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（W3 客户统计，product/22 §1 W3、admin-plan/A2 §3.5）：users-service 只读统计接口。
 * 由 overlay/patches.d/88-customer-stats.mjs 在 bootstrap/providers.php 注册（+1 行）。本包在 users-service 只加新文件。
 *
 *  GET /api/v1/internal/customer-stats?company_ids=1,2     批量（≤200）：C0 §3.2 键（成员关系数、正常 / 冻结、最近进入 / 登录、拥有者）+ 按级别计数
 *  GET /api/v1/internal/customer-stats/{cid}/inventory      summary + 成员关系元数据（user_id、状态、级别、加入 / 最近进入 / 最近登录时间；上限 2000）——不给手机号、姓名、邮箱、冻结原因
 *
 * 口令：X3 / 契约 23 E4 起只认独立统计口令 X-Customer-Stats-Token（强制验，见 Jdy2CustomerStatsToken）；本服务原有的服务间口令守卫照旧，custops 两把都带。
 */
class Jdy2CustomerStatsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2CustomerStatsToken::class])->prefix('api/v1/internal/customer-stats')->group(function (): void {
            Route::get('/', [Jdy2CustomerStatsController::class, 'batch']);
            Route::get('/{cid}/inventory', [Jdy2CustomerStatsController::class, 'inventory'])->whereNumber('cid');
        });
    }
}
