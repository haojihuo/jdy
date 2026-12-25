<?php

use App\Billing\CustomerOps\RequireCustopsOpsToken;
use App\Http\Controllers\Release\CompanyController;
use App\Http\Controllers\Release\ExportController;
use App\Http\Controllers\Release\HoldController;
use App\Http\Controllers\Release\PlatformController;
use Illuminate\Support\Facades\Route;

/* 到期缓冲与数据释放（契约 product/67 §7）。由 ReleaseServiceProvider 挂在 /api 下。没有任何「删企业数据」的接口。 */

// 企业端：经网关，登录身份
Route::prefix('v1/billing/release')->middleware(['billing.gateway', 'throttle:billing-api'])->group(function (): void {
    Route::get('/me', [CompanyController::class, 'me']);
    Route::post('/stay-free', [CompanyController::class, 'stayFree'])->middleware('billing.finance:super');
    // 整包导出（§18）：权限在 Exports 里判，开关没开、不归规则管时一律 404
    Route::get('/exports', [ExportController::class, 'index']);
    Route::post('/exports', [ExportController::class, 'start']);
    Route::get('/exports/{id}', [ExportController::class, 'show'])->where('id', '[1-9][0-9]{0,17}');
    Route::post('/exports/{id}/cancel', [ExportController::class, 'cancel'])->where('id', '[1-9][0-9]{0,17}');
    Route::get('/exports/{id}/parts/{no}', [ExportController::class, 'part'])->where('id', '[1-9][0-9]{0,17}')->where('no', '[1-9][0-9]{0,5}');
});

// 平台端：只给 custops-service 调（权限、二次验证、双人批准都在它那里做完），口令 X-Custops-Ops-Token
Route::prefix('v1/internal/billing/release')->middleware([RequireCustopsOpsToken::class, 'throttle:billing-internal'])->group(function (): void {
    Route::get('/cases', [PlatformController::class, 'cases']);
    Route::get('/cases/{id}', [PlatformController::class, 'case'])->whereNumber('id');
    Route::get('/rules', [PlatformController::class, 'rules']);
    Route::get('/batches', [PlatformController::class, 'batches']);
    Route::get('/notices', [PlatformController::class, 'notices']);
    Route::get('/runtime', [PlatformController::class, 'runtime']);
    Route::get('/exports', [PlatformController::class, 'exports']);
    Route::post('/rules/preview', [PlatformController::class, 'preview']);
    Route::post('/rules/apply', [PlatformController::class, 'applyRule']);
    Route::post('/batches/{id}/approve', [PlatformController::class, 'approveBatch'])->whereNumber('id');
    Route::post('/pause', [PlatformController::class, 'pause']);
    Route::post('/resume', [PlatformController::class, 'resume']);
    Route::post('/cases/{id}/phone-notice', [PlatformController::class, 'phone'])->whereNumber('id');
    Route::post('/companies/{cid}/{op}', [PlatformController::class, 'act'])->where('cid', '[1-9][0-9]{0,17}')->whereIn('op', ['extend', 'pause', 'unpause', 'restore', 'force']);
});

// 各服务来问停没停、停了多久（口令在控制器里核对，和 release-holds 同一个）
Route::get('v1/internal/billing/release/hold/{cid}', [HoldController::class, 'show'])->where('cid', '[1-9][0-9]{0,17}')->middleware('throttle:billing-internal');
