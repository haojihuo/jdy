<?php

/*
 * F 包路由（契约 §3、§5）：
 *   /api/v1/partner/delegations/customer/**   企业端（委托方）
 *   /api/v1/partner/delegations/workbench/**  伙伴端工作台
 *   /api/v1/partner/admin/delegations/**      平台端（platform.admin）
 *   /api/v1/internal/partner/**               内部（internal.token）
 * 功能开关（PARTNER_DELEGATION_ENABLED）在控制器里判（Concerns::gate），内部接口关着时 delegate-context 恒 valid=false。
 */

use App\Modules\Delegation\Http\Controllers\AdminController as A;
use App\Modules\Delegation\Http\Controllers\CustomerController as C;
use App\Modules\Delegation\Http\Controllers\InternalController as I;
use App\Modules\Delegation\Http\Controllers\WorkbenchController as W;
use Illuminate\Support\Facades\Route;

// 开关状态（不受开关本身约束）：页面在开关关闭时给「暂未开放」提示用（X2）
Route::get('v1/partner/delegations/features', [C::class, 'features'])->middleware('partner.web');

Route::prefix('v1/partner/delegations/customer')->middleware('partner.web')->group(function () {
    Route::get('templates', [C::class, 'templates']);
    Route::get('partners', [C::class, 'partners']);
    Route::get('/', [C::class, 'index']);
    Route::post('/', [C::class, 'store']);
    Route::get('{id}', [C::class, 'show'])->whereNumber('id');
    Route::put('{id}', [C::class, 'update'])->whereNumber('id');
    Route::put('{id}/ai-payer', [C::class, 'aiPayer'])->whereNumber('id');
    Route::get('{id}/timeline', [C::class, 'timelineOf'])->whereNumber('id');
    Route::get('{id}/staff', [C::class, 'staffOf'])->whereNumber('id');
    Route::get('{id}/sessions', [C::class, 'sessionsOf'])->whereNumber('id');
    Route::get('{id}/audit-logs', [C::class, 'auditLogs'])->whereNumber('id');
    Route::get('{id}/audit-logs/export', [C::class, 'auditExport'])->whereNumber('id');
    Route::get('{id}/data-changes', [C::class, 'dataChanges'])->whereNumber('id');
    Route::post('{id}/data-changes/rollback', [C::class, 'rollbackData'])->whereNumber('id');
    Route::get('{id}/submissions', [C::class, 'submissions'])->whereNumber('id');
    Route::get('{id}/submissions/{sid}', [C::class, 'submission'])->whereNumber('id')->whereNumber('sid');
    Route::post('{id}/submissions/{sid}/{verdict}', [C::class, 'review'])->whereNumber('id')->whereNumber('sid')->whereIn('verdict', ['approve', 'reject']);
    Route::post('{id}/publish/precheck', [C::class, 'precheck'])->whereNumber('id');
    Route::get('{id}/publish/precheck', [C::class, 'precheck'])->whereNumber('id');
    Route::post('{id}/publish', [C::class, 'publish'])->whereNumber('id');
    Route::post('{id}/preview/enter', [C::class, 'previewEnter'])->whereNumber('id');
    Route::post('{id}/{action}', [C::class, 'action'])->whereNumber('id')
        ->whereIn('action', ['send', 'cancel', 'pause', 'resume', 'terminate', 'extend', 'go-live', 'rollback', 'accept', 'retry-prepare']);
});

Route::prefix('v1/partner/delegations/workbench')->middleware('partner.web')->group(function () {
    Route::get('/', [W::class, 'index']);
    Route::get('staff-candidates', [W::class, 'staffCandidates']);
    Route::get('{id}', [W::class, 'show'])->whereNumber('id');
    Route::get('{id}/staff', [W::class, 'staffOf'])->whereNumber('id');
    Route::get('{id}/timeline', [W::class, 'timelineOf'])->whereNumber('id');
    Route::post('{id}/accept', [W::class, 'accept'])->whereNumber('id');
    Route::post('{id}/decline', [W::class, 'decline'])->whereNumber('id');
    Route::put('{id}/staff', [W::class, 'setStaff'])->whereNumber('id');
    Route::post('{id}/enter', [W::class, 'enter'])->whereNumber('id');
    Route::put('{id}/progress', [W::class, 'progress'])->whereNumber('id');
    Route::post('{id}/submit', [W::class, 'submit'])->whereNumber('id');
    Route::post('{id}/withdraw', [W::class, 'withdraw'])->whereNumber('id');
    Route::post('{id}/request-terminate', [W::class, 'requestTerminate'])->whereNumber('id');
});

Route::prefix('v1/partner/admin/delegations')->middleware('partner.admin')->group(function () {
    Route::get('/', [A::class, 'index']);
    Route::get('summary', [A::class, 'summary']);
    Route::get('design-locks', [A::class, 'designLocks']);
    Route::post('design-locks/{lockId}/force-unlock', [A::class, 'forceUnlock'])->whereNumber('lockId');
    Route::get('{id}', [A::class, 'show'])->whereNumber('id');
    Route::get('{id}/audit-logs', [A::class, 'auditLogs'])->whereNumber('id');
    Route::get('{id}/timeline', [A::class, 'timelineOf'])->whereNumber('id');
    Route::post('{id}/pause', [A::class, 'pause'])->whereNumber('id');
    Route::post('{id}/resume', [A::class, 'resume'])->whereNumber('id');
    Route::post('{id}/terminate', [A::class, 'terminate'])->whereNumber('id');
    // W4（F §5 第 24 条）：卡在发布中的单子——检查能否终止、发起双人终止（复核走 /admin/reviews/{id}/approve）
    Route::get('{id}/force-terminate', [A::class, 'forceTerminateCheck'])->whereNumber('id');
    Route::post('{id}/force-terminate', [A::class, 'forceTerminate'])->whereNumber('id');
});

Route::prefix('v1/internal/partner')->middleware('partner.internal')->group(function () {
    Route::get('delegate-context', [I::class, 'context']);
    Route::get('design-locks', [I::class, 'designLocks']);
    Route::post('audit/ingest', [I::class, 'ingest']);
    Route::post('data-changes', [I::class, 'recordChange']);
    // forms-service 回滚时兑换一次性回滚票据（X2：forms 回滚口的企业号 / 目标只认票据，不信请求体）
    Route::post('data-changes/rollback-tickets/redeem', [I::class, 'redeemRollbackTicket']);
    Route::put('data-changes/{id}', [I::class, 'finishChange'])->whereNumber('id');
    Route::post('delegation-sessions', [I::class, 'session']);
});
