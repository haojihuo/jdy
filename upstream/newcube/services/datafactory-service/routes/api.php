<?php

use App\Http\Controllers\CubeDataSourceController;
use App\Http\Controllers\DashboardOutputInternalController;
use App\Http\Controllers\DatabaseDatasetController;
use App\Http\Controllers\DataSourceController;
use App\Http\Controllers\ExternalConnectionController;
use App\Http\Controllers\FileImportController;
use App\Http\Controllers\FlowController;
use App\Http\Controllers\FlowRunLogController;
use App\Http\Controllers\FlowScheduleController;
use App\Http\Controllers\FlowScheduledRunController;
use App\Http\Controllers\TenantSelfCrudProbeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->middleware([
    'ensure.default.company.id.header',
    'configure.tenant.data.plane',
])->group(function () {
    Route::post('/tenant/self-crud-probe', TenantSelfCrudProbeController::class);
    Route::get('/data-sources', [DataSourceController::class, 'index']);
    Route::get('/data-sources/test', [DataSourceController::class, 'test']);
    Route::get('/data-sources/{sourceCode}/fields', [DataSourceController::class, 'fields']);
    Route::get('/data-sources/{sourceCode}/preview', [DataSourceController::class, 'preview']);
    Route::get('/flows', [FlowController::class, 'index']);
    Route::get('/flows/quota', [FlowController::class, 'quota']);
    Route::get('/flows/{flowId}', [FlowController::class, 'show'])->whereNumber('flowId');
    Route::get('/flows/{flowId}/output-data', [FlowController::class, 'outputData'])->whereNumber('flowId');
    Route::patch('/flows/title', [FlowController::class, 'updateTitle']);
    Route::post('/flows/save', [FlowController::class, 'save']);
    Route::post('/flows/{flowId}/publish', [FlowController::class, 'publish'])->whereNumber('flowId');
    Route::post('/flows/{flowId}/copy', [FlowController::class, 'copy'])->whereNumber('flowId');
    Route::post('/flows/{flowId}/draft', [FlowController::class, 'saveDraft'])->whereNumber('flowId');
    Route::get('/flows/{flowId}/draft', [FlowController::class, 'getDraft'])->whereNumber('flowId');
    Route::delete('/flows/{flowId}/draft', [FlowController::class, 'discardDraft'])->whereNumber('flowId');
    Route::delete('/flows/{flowId}', [FlowController::class, 'destroy'])->whereNumber('flowId');
    Route::get('/flows/{flowId}/schedule', [FlowScheduleController::class, 'show'])->whereNumber('flowId');
    Route::post('/flows/{flowId}/schedule', [FlowScheduleController::class, 'store'])->whereNumber('flowId');
    Route::get('/flows/{flowId}/scheduled-run', [FlowScheduledRunController::class, 'run'])
        ->middleware('cron.callback.secret')
        ->whereNumber('flowId');
    Route::get('/flows/{flowId}/run-logs', [FlowRunLogController::class, 'index'])->whereNumber('flowId');
    Route::get('/flows/{flowId}/run-logs/{logId}', [FlowRunLogController::class, 'show'])->whereNumber('flowId')->whereNumber('logId');
    Route::get('/flows/{flowId}/run-logs/{logId}/status', [FlowRunLogController::class, 'status'])->whereNumber('flowId')->whereNumber('logId');
    Route::post('/flows/{flowId}/run', [FlowRunLogController::class, 'run'])->whereNumber('flowId');
    Route::post('/flows/{flowId}/run-logs/{logId}/rerun', [FlowRunLogController::class, 'rerun'])->whereNumber('flowId')->whereNumber('logId');
    Route::post('/file-import/upload', [FileImportController::class, 'upload']);
    Route::post('/file-import/{jobId}/parse', [FileImportController::class, 'parse']);
    Route::post('/file-import/{jobId}/confirm', [FileImportController::class, 'confirm']);
    Route::delete('/file-import/sources/{sourceCode}', [FileImportController::class, 'destroySource']);

    Route::get('/connections', [ExternalConnectionController::class, 'index']);
    Route::post('/connections', [ExternalConnectionController::class, 'store']);
    Route::post('/connections/test', [ExternalConnectionController::class, 'test']);
    Route::put('/connections/{connectionId}', [ExternalConnectionController::class, 'update'])->whereNumber('connectionId');
    Route::delete('/connections/{connectionId}', [ExternalConnectionController::class, 'destroy'])->whereNumber('connectionId');
    Route::get('/connections/{connectionId}/tables', [ExternalConnectionController::class, 'tables'])->whereNumber('connectionId');
    Route::get('/connections/{connectionId}/tables/{table}/fields', [ExternalConnectionController::class, 'fields'])->whereNumber('connectionId');
    Route::post('/datasets/database', [DatabaseDatasetController::class, 'store']);

    // 仪表盘内部查询：网关校验仪表盘查看/搭建权后调用，不要求用户具备数据工厂操作权限
    Route::get('/internal/data-factory/dashboard-query/flows', [DashboardOutputInternalController::class, 'flows']);
    Route::get('/internal/data-factory/dashboard-query/flows/{flowId}/fields', [DashboardOutputInternalController::class, 'fields'])->whereNumber('flowId');
    Route::post('/internal/data-factory/dashboard-query/rows', [DashboardOutputInternalController::class, 'rows']);
    Route::post('/internal/data-factory/dashboard-query/field-distinct', [DashboardOutputInternalController::class, 'fieldDistinct']);
    Route::post('/internal/data-factory/dashboard-query/aggregate', [DashboardOutputInternalController::class, 'aggregate']);

    Route::get('/cube/apps', [CubeDataSourceController::class, 'apps']);
    Route::get('/cube/apps/{appId}/menus', [CubeDataSourceController::class, 'menus'])->whereNumber('appId');
    Route::get('/cube/menus/{menuId}/fields', [CubeDataSourceController::class, 'fields'])->whereNumber('menuId');
    Route::post('/cube/menus/{menuId}/preview', [CubeDataSourceController::class, 'preview'])->whereNumber('menuId');
    Route::post('/datasets/cube-menu', [CubeDataSourceController::class, 'store']);
});
