<?php

use App\Http\Controllers\AdminQueryController;
use App\Http\Controllers\ChainQueryController;
use App\Http\Controllers\IngestController;
use App\Http\Controllers\SysQueryController;
use Illuminate\Support\Facades\Route;

/*
 * 两组入口（契约 product/22 D2；设计 admin-plan/A3 §2.3、§2.5）：
 *   POST /api/v1/internal/log/ingest     各服务（网关 spool、jdy-log-client outbox）写入，头 X-Log-Internal-Token + X-Service-Name
 *   GET  /api/v1/log/admin/*              平台端只读查询：只由网关转发（X-Log-Gateway-Token + X-Platform-Admin: 1 + X-User-Id）；
 *                                        每次查询都写 log_access_audit（谁看过日志）
 * 第一波不开企业端查询（LG7 第二波），也没有任何改 / 删接口。
 */
Route::prefix('v1/internal/log')->middleware(['log.internal', 'throttle:log-ingest'])->group(function (): void {
    Route::post('/ingest', [IngestController::class, 'ingest']);
});

Route::prefix('v1/log/admin')->middleware(['log.admin', 'throttle:log-admin'])->group(function (): void {
    Route::get('/login', [AdminQueryController::class, 'login']);
    Route::get('/audit', [AdminQueryController::class, 'audit']);
    Route::get('/events', [AdminQueryController::class, 'events']);
    Route::get('/security', [AdminQueryController::class, 'security']);
    Route::get('/access', [AdminQueryController::class, 'access']);
    // X1：系统运行（LG5 摘要 / 任务 / 健康 / 最近 N 行）与汇聚器状态（LG4）
    Route::get('/sys/top', [SysQueryController::class, 'top']);
    Route::get('/sys/digest', [SysQueryController::class, 'digest']);
    Route::get('/sys/trend', [SysQueryController::class, 'trend']);
    Route::get('/sys/jobs', [SysQueryController::class, 'jobs']);
    Route::get('/sys/job-runs', [SysQueryController::class, 'jobRuns']);
    Route::get('/sys/health', [SysQueryController::class, 'health']);
    Route::get('/sys/sync', [SysQueryController::class, 'sync']);
    Route::get('/sys/tail', [SysQueryController::class, 'tailIndex']);
    Route::get('/sys/tail/{key}', [SysQueryController::class, 'tail'])->where('key', '[a-z0-9][a-z0-9._-]{1,63}');
    // Y5 / F6：哈希链状态（链头、最近校验、锚点）；只读，网关 GET /api/v1/platform/logs/chain 转发
    Route::get('/chain', [ChainQueryController::class, 'show']);
});
