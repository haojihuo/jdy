<?php

use App\Http\Controllers\PrecheckController;
use App\Http\Controllers\SandboxGrantController;
use App\Http\Controllers\TaskController;
use Illuminate\Support\Facades\Route;

/*
 * 内部接口（只有 partner-service 调；网关不转发）。口令头 X-Installer-Internal-Token。
 * 25-installer-service.sh 的自检打 GET /api/v1/internal/installer/tasks/0：带口令 404、不带 403。
 */
Route::prefix('v1/internal/installer')->middleware('installer.token')->group(function () {
    Route::post('tasks', [TaskController::class, 'store']);
    Route::get('tasks', [TaskController::class, 'index']);
    Route::get('tasks/{id}', [TaskController::class, 'show'])->whereNumber('id');
    Route::post('tasks/{id}/cancel', [TaskController::class, 'cancel'])->whereNumber('id');
    // 发布预检的冲突检测（只读生产，同步）
    Route::post('precheck', PrecheckController::class);
    Route::get('tasks/{id}/artifacts/{name}', [TaskController::class, 'artifact'])->whereNumber('id')->where('name', '[a-z_]+');
    // 沙箱销毁后收回 installer_rw 的逐库授权（K 包）
    Route::post('sandbox-grants/{companyId}/revoke', [SandboxGrantController::class, 'revoke'])->whereNumber('companyId');
});

// W3 客户中心统计（只读）
require __DIR__.'/customer_stats.php';
