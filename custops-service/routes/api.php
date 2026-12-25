<?php

use App\Http\Controllers\CustomerController;
use App\Http\Controllers\ScoreRuleController;
use App\Http\Controllers\SourceController;
use App\Http\Controllers\TagController;
use Illuminate\Support\Facades\Route;

/*
 * custops-service 对网关的 API（C0 §4）：/api/v1/platform/customer-center/*，只接受网关转发（custops.admin = 网关口令 + 平台管理员 + 限流）。
 * 本服务没有 internal 路由（第一波不做事件增量刷新）。X3 加了评分趋势与评分规则（版本、试算、双人复核的变更单）。
 */
Route::prefix('v1/platform/customer-center')->middleware('custops.admin')->group(function (): void {
    Route::get('/customers', [CustomerController::class, 'index']);
    Route::get('/stats', [CustomerController::class, 'stats']);
    Route::get('/filters', [CustomerController::class, 'filters']);
    Route::get('/customers/{id}/overview', [CustomerController::class, 'overview'])->whereNumber('id');
    Route::get('/customers/{id}/tabs/{tab}', [CustomerController::class, 'tab'])->whereNumber('id')->where('tab', '[a-z_-]{1,32}');
    Route::get('/customers/{id}/definitions/{service}/{kind}/{defId}', [CustomerController::class, 'definition'])
        ->whereNumber('id')->where(['service' => '[a-z_]{1,32}', 'kind' => '[a-z_]{1,32}', 'defId' => '[A-Za-z0-9_-]{1,64}']);
    Route::post('/customers/{id}/refresh', [CustomerController::class, 'refresh'])->whereNumber('id');
    Route::put('/customers/{id}/tags', [TagController::class, 'setCustomerTags'])->whereNumber('id');

    Route::get('/tags', [TagController::class, 'index']);
    Route::post('/tags', [TagController::class, 'store']);
    Route::delete('/tags/{id}', [TagController::class, 'destroy'])->whereNumber('id');

    Route::get('/sources', [SourceController::class, 'index']);

    // X3：评分趋势（cs_health_daily）与评分规则版本 / 变更待审单（E2 同形接口）
    Route::get('/customers/{id}/health-trend', [CustomerController::class, 'healthTrend'])->whereNumber('id');
    Route::get('/score-rules', [ScoreRuleController::class, 'index']);
    Route::get('/score-rules/versions/{version}', [ScoreRuleController::class, 'version'])->where('version', '[1-9][0-9]{0,8}');
    Route::post('/score-rules/preview', [ScoreRuleController::class, 'preview']);
    Route::get('/score-rules/changes', [ScoreRuleController::class, 'listChanges']);
    Route::post('/score-rules/changes', [ScoreRuleController::class, 'submit']);
    Route::post('/score-rules/changes/{id}/approve', [ScoreRuleController::class, 'approve'])->where('id', '[1-9][0-9]{0,17}');
    Route::post('/score-rules/changes/{id}/reject', [ScoreRuleController::class, 'reject'])->where('id', '[1-9][0-9]{0,17}');
    Route::post('/score-rules/changes/{id}/withdraw', [ScoreRuleController::class, 'withdraw'])->where('id', '[1-9][0-9]{0,17}');
});

// Y2（契约 24 Y2、A2 §3.4 C7）：客户运维动作——运维单 发起 → 复核 → 执行 → 结果（app/Ops/*）。
// 路径按 Y1-权限点.md §4.3 预登记（网关 ops.perm 按路径判点）：POST ops-requests/{action} 发起；ops-requests/changes/* 按 X4 同形审单。
Route::prefix('v1/platform/customer-center/ops-requests')->middleware('custops.admin')->group(function (): void {
    $rid = '[1-9][0-9]{0,17}';
    Route::get('/actions', [\App\Ops\OpsController::class, 'actions']);
    Route::get('/customers/{id}/context', [\App\Ops\OpsController::class, 'context'])->where('id', '[1-9][0-9]{0,17}');
    Route::get('/changes', [\App\Ops\OpsController::class, 'list']);
    foreach (['approve', 'reject', 'withdraw', 'retry'] as $step) {
        Route::post('/changes/{rid}/'.$step, [\App\Ops\OpsController::class, $step])->where('rid', $rid);
    }
    Route::post('/{action}', [\App\Ops\OpsController::class, 'submit'])->whereIn('action', array_keys(\App\Ops\OpsActions::DEFS));
});

// 已删除系统留底（契约 product/60 §3.2）；找回、延长走上面的运维单
Route::prefix('v1/platform/customer-center/system-trash')->middleware('custops.admin')->group(function (): void {
    Route::get('/', [\App\Ops\SystemTrashController::class, 'index']);
    Route::get('/settings', [\App\Ops\SystemTrashController::class, 'settings']);
    Route::put('/settings', [\App\Ops\SystemTrashController::class, 'saveSettings']);
});

/*
 * Y3 只读代查看（契约 product/24 Y3；控制器 SupportView*Controller，业务 app/SupportView）。开关 CUSTOMER_SUPPORT_VIEW_ENABLED 关 = 一律 404。
 *   平台端 /api/v1/platform/support-view/*（网关口令 + 平台管理员）；企业端 /api/v1/tenant/support-grants*（网关口令 + 企业超管）；
 *   网关内部 /api/v1/internal/support/*（只认网关口令：逐请求校验只读 token、退出）。
 */
Route::prefix('v1/platform/support-view')->middleware(['custops.admin', 'support.gate:platform'])->group(function (): void {
    Route::get('/grants', [App\Http\Controllers\SupportViewPlatformController::class, 'grants']);
    Route::post('/requests', [App\Http\Controllers\SupportViewPlatformController::class, 'submit']);
    Route::get('/requests/changes', [App\Http\Controllers\SupportViewPlatformController::class, 'listChanges']);
    Route::post('/requests/changes/{id}/approve', [App\Http\Controllers\SupportViewPlatformController::class, 'approve'])->where('id', '[1-9][0-9]{0,17}');
    Route::post('/requests/changes/{id}/reject', [App\Http\Controllers\SupportViewPlatformController::class, 'reject'])->where('id', '[1-9][0-9]{0,17}');
    Route::post('/requests/changes/{id}/withdraw', [App\Http\Controllers\SupportViewPlatformController::class, 'withdraw'])->where('id', '[1-9][0-9]{0,17}');
    Route::post('/requests/{id}/enter', [App\Http\Controllers\SupportViewPlatformController::class, 'enter'])->where('id', '[1-9][0-9]{0,17}');
    Route::post('/sessions/{id}/reenter', [App\Http\Controllers\SupportViewPlatformController::class, 'reenter'])->where('id', '[1-9][0-9]{0,17}');
    Route::post('/sessions/{id}/end', [App\Http\Controllers\SupportViewPlatformController::class, 'end'])->where('id', '[1-9][0-9]{0,17}');
    Route::get('/sessions', [App\Http\Controllers\SupportViewPlatformController::class, 'sessions']);
    Route::post('/exchange', [App\Http\Controllers\SupportViewPlatformController::class, 'exchange']);
});
Route::prefix('v1/tenant/support-grants')->middleware(['support.gate:tenant', 'throttle:custops-api'])->group(function (): void {
    Route::get('/', [App\Http\Controllers\SupportViewTenantController::class, 'index']);
    Route::post('/', [App\Http\Controllers\SupportViewTenantController::class, 'store']);
    Route::post('/{id}/revoke', [App\Http\Controllers\SupportViewTenantController::class, 'revoke'])->where('id', '[1-9][0-9]{0,17}');
});
Route::prefix('v1/internal/support')->middleware(['support.gate:internal'])->group(function (): void {
    Route::post('/introspect', [App\Http\Controllers\SupportViewInternalController::class, 'introspect']);
    Route::post('/exit', [App\Http\Controllers\SupportViewInternalController::class, 'exit']);
});
