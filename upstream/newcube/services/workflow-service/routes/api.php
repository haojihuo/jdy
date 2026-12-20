<?php

use App\Http\Controllers\ApprovalFlowController;
use App\Http\Controllers\ApprovalRuntimeController;
use App\Http\Controllers\TenantSelfCrudProbeController;
use App\Http\Controllers\WorkflowController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 联调/验收：租户库 MySQL + Mongo 最小 CRUD 探针；请求头 X-Company-Id
    Route::post('/tenant/self-crud-probe', TenantSelfCrudProbeController::class);

    Route::get('/flows/definitions', [WorkflowController::class, 'index']);
    Route::post('/flows/definitions', [WorkflowController::class, 'store']);
    Route::post('/flows/instances', [WorkflowController::class, 'startInstance']);

    // 审批流模板（按栏目多版本，存租户库；租户上下文走 X-Company-Id / X-User-Id）
    Route::get('/approval-flows', [ApprovalFlowController::class, 'index']);
    Route::get('/approval-flows/current', [ApprovalFlowController::class, 'current']);
    Route::post('/approval-flows', [ApprovalFlowController::class, 'store']);
    Route::post('/approval-flows/versions', [ApprovalFlowController::class, 'createVersion']);
    Route::post('/approval-flows/{id}/enable', [ApprovalFlowController::class, 'enable'])->whereNumber('id');
    Route::get('/approval-flows/{id}', [ApprovalFlowController::class, 'show'])->whereNumber('id');
    Route::delete('/approval-flows/{id}', [ApprovalFlowController::class, 'destroy'])->whereNumber('id');

    // 审批流运行时：启流 / 待办 / 同意拒绝退回 / 发起人撤回 / 退回后重新提交 / 审批中改表单
    Route::post('/approval-runtime/start', [ApprovalRuntimeController::class, 'start']);
    Route::post('/approval-runtime/resubmit', [ApprovalRuntimeController::class, 'resubmit']);
    Route::post('/approval-runtime/sync-form-data', [ApprovalRuntimeController::class, 'syncFormData']);
    Route::get('/approval-runtime/instance-state', [ApprovalRuntimeController::class, 'instanceState']);
    Route::get('/approval-runtime/readiness', [ApprovalRuntimeController::class, 'readiness']);
    Route::get('/approval-runtime/instances/mine', [ApprovalRuntimeController::class, 'myInitiated']);
    Route::get('/approval-runtime/instances/by-forms', [ApprovalRuntimeController::class, 'statesByForms']);
    Route::get('/approval-runtime/instances/{id}', [ApprovalRuntimeController::class, 'showInstance'])->whereNumber('id');
    Route::post('/approval-runtime/instances/{id}/revoke', [ApprovalRuntimeController::class, 'revoke'])->whereNumber('id');
    Route::get('/approval-runtime/tasks/mine/count', [ApprovalRuntimeController::class, 'myTodoCount']);
    Route::get('/approval-runtime/tasks/mine', [ApprovalRuntimeController::class, 'myTasks']);
    Route::post('/approval-runtime/tasks/{id}/actions', [ApprovalRuntimeController::class, 'act'])->whereNumber('id');
    Route::post('/approval-runtime/tasks/{id}/read', [ApprovalRuntimeController::class, 'markRead'])->whereNumber('id');
});
