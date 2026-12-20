<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2CustomerStatsController;
use App\Http\Middleware\Jdy2CustomerStatsToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（W3 客户统计，product/22 §1 W3、admin-plan/A2 §3.5）：oss-service 只读统计接口。
 * 由 overlay/patches.d/88-customer-stats.mjs 在 bootstrap/providers.php 注册（+1 行）。
 *
 *  GET /api/v1/internal/customer-stats?company_ids=1,2     批量（≤200）：files / storage_mb / recycle_files / recycle_mb（C0 §3.7）+ 衍生图、最近上传
 *  GET /api/v1/internal/customer-stats/{cid}/inventory      （C0 不要求，排障用）summary + 按业务域、MIME 大类分组的计数与容量（不列文件名、不给下载地址）
 *
 * 口径：oss_files.enterprise_id = 企业；deleted_at 为空 = 在用，非空 = 回收站（彻底删除是物理删，不再计）。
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
