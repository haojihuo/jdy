<?php

/*
 * G 包路由（契约 §3）。routes/api.php 已在 /api 前缀下，这里从 v1 写起。
 *   /api/v1/partner/sandbox/**         企业端 / 伙伴端（partner.web）：差异审核、发布预检、发布、回滚、任务日志
 *   /api/v1/partner/admin/sandbox/**   平台端（partner.admin）：沙箱列表 / 详情 / 任务日志 / 强制同步 / 提前销毁（双人）
 *                                      W1：residuals 残留清理队列（列表 / 详情 / 发起重试或标记已处理（双人）/ 补收老记录）
 * F 调 G 不走 HTTP，走 App\Modules\Sandbox\Contracts\SandboxGateway。
 */

use App\Modules\Sandbox\Http\AdminResidualController as Res;
use App\Modules\Sandbox\Http\AdminSandboxController as Adm;
use App\Modules\Sandbox\Http\SandboxController as C;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/partner/sandbox')->middleware('partner.web')->group(function () {
    Route::get('delegations/{id}/status', [C::class, 'status'])->whereNumber('id');
    Route::get('delegations/{id}/submissions/{sid}/review', [C::class, 'review'])->whereNumber(['id', 'sid']);
    Route::post('delegations/{id}/submissions/{sid}/review/refresh', [C::class, 'refresh'])->whereNumber(['id', 'sid']);
    Route::get('delegations/{id}/submissions/{sid}/precheck', [C::class, 'precheck'])->whereNumber(['id', 'sid']);
    Route::post('delegations/{id}/submissions/{sid}/publish', [C::class, 'publish'])->whereNumber(['id', 'sid']);
    Route::get('delegations/{id}/publishes/latest', [C::class, 'latestPublish'])->whereNumber('id');
    Route::post('delegations/{id}/rollback', [C::class, 'rollback'])->whereNumber('id');
    Route::get('tasks/{taskId}', [C::class, 'task'])->whereNumber('taskId');
});

Route::prefix('v1/partner/admin/sandbox')->middleware('partner.admin')->group(function () {
    Route::get('sandboxes', [Adm::class, 'index']);
    Route::get('sandboxes/{id}', [Adm::class, 'show'])->whereNumber('id');
    Route::post('sandboxes/{id}/sync', [Adm::class, 'sync'])->whereNumber('id');
    Route::post('sandboxes/{id}/destroy', [Adm::class, 'destroy'])->whereNumber('id');
    Route::get('tasks/{taskId}', [Adm::class, 'task'])->whereNumber('taskId');
    Route::get('residuals', [Res::class, 'index']);
    Route::get('residuals/{id}', [Res::class, 'show'])->whereNumber('id');
    Route::post('residuals/request', [Res::class, 'request']);
    Route::post('residuals/harvest', [Res::class, 'harvest']);
});
