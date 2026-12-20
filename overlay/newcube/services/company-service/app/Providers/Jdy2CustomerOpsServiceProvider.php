<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2CustomerOpsController;
use App\Http\Middleware\Jdy2CustomerOpsToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（Y2 客户运维动作，契约 product/24 Y2）：custops-service 复核通过后调的最小内部接口。
 * 由 overlay/patches.d/94-customer-ops.mjs 在 bootstrap/providers.php 注册（+1 行）。
 *
 *  POST /api/v1/internal/customer-ops/companies/{cid}/suspend   {reason, reason_type?, operator_user_id?, ops_request_id?}  暂停（强制下线全部成员）
 *  POST /api/v1/internal/customer-ops/companies/{cid}/restore   {reason, operator_user_id?, ops_request_id?}               恢复（只从「暂停」恢复）
 *
 * 口令：X-Custops-Ops-Token（Jdy2CustomerOpsToken，强制验）；按状态天然幂等（已暂停再暂停 / 已正常再恢复 = 成功，already=true）。
 * 执行复用上游 CompanyStatusService（与平台「客户管理 → 关停 / 恢复」同一段代码，状态日志照写）。
 */
class Jdy2CustomerOpsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', Jdy2CustomerOpsToken::class])->prefix('api/v1/internal/customer-ops')->group(function (): void {
            Route::post('/companies/{cid}/{op}', [Jdy2CustomerOpsController::class, 'execute'])
                ->where('cid', '[1-9][0-9]{0,17}')->whereIn('op', ['suspend', 'restore']);
        });
    }
}
