<?php

use App\Http\Controllers\FormDashboardQueryInternalController;
use App\Http\Controllers\FormDesignerDataSourcesController;
use App\Http\Controllers\FormDesignerDefinitionsController;
use App\Http\Controllers\FormInstancesController;
use App\Http\Controllers\FormsController;
use App\Http\Controllers\TenantSelfCrudProbeController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // 联调/验收：租户库 MySQL + Mongo 最小 CRUD 探针；请求头 X-Company-Id
    Route::post('/tenant/self-crud-probe', TenantSelfCrudProbeController::class);

    Route::get('/forms/schemas/{key}', [FormsController::class, 'show']);
    Route::post('/forms/schemas', [FormsController::class, 'store']);

    // 表单设计器：完整 schema 落租户库（Mongo + MySQL 索引）；请求头 X-Company-Id、可选 X-User-Id
    Route::get('/forms/designer/data-sources/display-fields', [FormDesignerDataSourcesController::class, 'displayFields']);
    Route::get('/forms/designer/data-sources', [FormDesignerDataSourcesController::class, 'index']);
    Route::post('/forms/designer/definitions', [FormDesignerDefinitionsController::class, 'store']);
    Route::get('/forms/designer/definitions', [FormDesignerDefinitionsController::class, 'show']);

    // 表单实例：按 definition_id 保存用户填写数据（含子表）；请求头 X-Company-Id、可选 X-User-Id
    // 按表单字段查询实例：筛选/关键词/排序/分页在 Mongo 侧完成，仍套 X-Form-* 数据权限
    Route::post('/forms/instances/query', [FormInstancesController::class, 'query']);
    Route::get('/forms/instances/detail', [FormInstancesController::class, 'detail']);
    Route::get('/forms/instances/subform-lines', [FormInstancesController::class, 'subformLines']);
    Route::post('/forms/instances/subform-lines', [FormInstancesController::class, 'storeSubformLine']);
    Route::patch('/forms/instances/subform-lines', [FormInstancesController::class, 'updateSubformLine']);
    Route::delete('/forms/instances/subform-lines', [FormInstancesController::class, 'destroySubformLine']);
    Route::patch('/forms/instances', [FormInstancesController::class, 'update']);
    Route::delete('/forms/instances', [FormInstancesController::class, 'destroy']);
    Route::get('/forms/instances', [FormInstancesController::class, 'index']);
    Route::post('/forms/instances', [FormInstancesController::class, 'store']);

    // 仪表盘展示态内部查询：网关校验仪表盘查看权后调用，不套表单 data_scope
    Route::post('/internal/forms/dashboard-query/table', [FormDashboardQueryInternalController::class, 'tablePage']);
    Route::post('/internal/forms/dashboard-query/field-distinct', [FormDashboardQueryInternalController::class, 'fieldDistinct']);
    Route::post('/internal/forms/dashboard-query/aggregate', [FormDashboardQueryInternalController::class, 'aggregate']);
});
