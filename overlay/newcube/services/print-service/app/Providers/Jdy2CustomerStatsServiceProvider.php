<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2CustomerStatsController;
use App\Http\Middleware\Jdy2CustomerStatsToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（W3 客户统计，product/22 §1 W3、admin-plan/A2 §3.5）：print-service 只读统计接口。
 * 由 overlay/patches.d/88-customer-stats.mjs 在 bootstrap/providers.php 注册（+1 行）。
 *
 *  GET /api/v1/internal/customer-stats?company_ids=1,2                 批量（≤200）：tenant_db、templates（C0 §3.5）+ 系统 / 栏目数、最近修改
 *  GET /api/v1/internal/customer-stats/{cid}/inventory                  summary + templates[]（id、名称、系统、栏目、默认、时间；上限 1000）
 *  GET /api/v1/internal/customer-stats/{cid}/templates/{id}[?system_id=] 只读模板版式 kind=print_template（Mongo 正文，经 PrintTemplateService::show；密钥打码）
 *      模板 id 是按系统分表各自自增的，不同系统会撞号：custops 从 inventory 拿到 system_id 一并带上；不带且撞号 → 409 AMBIGUOUS_ID。
 *
 * 两套表名都认：按系统分表 system_<app>_print_templates（B1 开，线上现状）与旧单表 print_templates。软删除不计入。
 * 口令：X3 / 契约 23 E4 起只认独立统计口令 X-Customer-Stats-Token（强制验，见 Jdy2CustomerStatsToken）；本服务原有的服务间口令守卫照旧，custops 两把都带。
 */
class Jdy2CustomerStatsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2CustomerStatsToken::class])->prefix('api/v1/internal/customer-stats')->group(function (): void {
            Route::get('/', [Jdy2CustomerStatsController::class, 'batch']);
            Route::get('/{cid}/inventory', [Jdy2CustomerStatsController::class, 'inventory'])->whereNumber('cid');
            Route::get('/{cid}/templates/{id}', [Jdy2CustomerStatsController::class, 'template'])->whereNumber('cid')->whereNumber('id');
        });
    }
}
