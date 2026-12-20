<?php

use App\Http\Controllers\Admin\MeController;
use App\Http\Controllers\Admin\PipelineController;
use App\Http\Controllers\Admin\PmController;
use App\Http\Controllers\Admin\PrototypeController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SystemsController;
use Illuminate\Support\Facades\Route;

/*
 * 控制面业务接口（经平台网关 /api/v1/hardsys/** 透传，带租户上下文 X-Company-Id / X-User-Id）。
 * 读：任何已登录成员；写：企业超管 / 管理员（hs.admin）。
 */
Route::prefix('v1/hardsys')->group(function (): void {
    Route::get('/ping', fn () => response()->json(['pong' => true, 'service' => config('app.name')]));

    Route::middleware('hs.platform')->group(function (): void {
        Route::get('/me', [MeController::class, 'me']);
        Route::get('/menu', [MeController::class, 'menu']);
        Route::post('/systems/{id}/session', [SystemsController::class, 'session'])->whereNumber('id');

        Route::middleware(['hs.admin', 'hs.quota'])->group(function (): void {
            Route::get('/platform/members', [MeController::class, 'members']);
            Route::get('/platform/depts', [MeController::class, 'depts']);

            Route::get('/workspaces', [SystemsController::class, 'workspaces']);
            Route::get('/systems', [SystemsController::class, 'index']);
            Route::post('/systems', [SystemsController::class, 'store']);
            Route::get('/systems/{id}', [SystemsController::class, 'show'])->whereNumber('id');
            Route::put('/systems/{id}', [SystemsController::class, 'update'])->whereNumber('id');
            Route::put('/systems/{id}/visibility', [SystemsController::class, 'visibility'])->whereNumber('id');
            Route::put('/systems/{id}/scopes', [SystemsController::class, 'scopes'])->whereNumber('id');
            Route::get('/systems/{id}/role-mappings', [SystemsController::class, 'roleMappings'])->whereNumber('id');
            Route::put('/systems/{id}/role-mappings', [SystemsController::class, 'putRoleMappings'])->whereNumber('id');
            Route::post('/systems/{id}/deploy', [SystemsController::class, 'deploy'])->whereNumber('id');
            Route::post('/systems/{id}/undeploy', [SystemsController::class, 'undeploy'])->whereNumber('id');
            Route::get('/systems/{id}/deployments', [SystemsController::class, 'deployments'])->whereNumber('id');
            Route::get('/systems/{id}/audit', [SystemsController::class, 'audit'])->whereNumber('id');
            Route::get('/systems/{id}/stats', [SystemsController::class, 'stats'])->whereNumber('id');

            // 第 2 批：AI 产品经理工作台
            Route::prefix('/systems/{id}')->whereNumber('id')->group(function (): void {
                Route::post('/pm/start', [PmController::class, 'start']);
                Route::get('/pm', [PmController::class, 'show']);
                Route::get('/pm/messages', [PmController::class, 'messages']);
                Route::get('/pm/events', [PmController::class, 'events']);
                Route::post('/pm/answer', [PmController::class, 'answer']);
                Route::post('/pm/message', [PmController::class, 'message']);
                Route::post('/pm/defaults', [PmController::class, 'defaults']);
                Route::post('/pm/stop', [PmController::class, 'stop']);
                Route::post('/pm/resume', [PmController::class, 'resume']);
                Route::post('/pm/plan', [PmController::class, 'requestPlan']);
                Route::get('/pm/research', [PmController::class, 'research']);
                Route::get('/pm/search-log', [PmController::class, 'searchLog']);
                Route::get('/pm/report', [PmController::class, 'report']);
                Route::post('/pm/report/select', [PmController::class, 'reportSelect']);
                Route::get('/pm/requirements', [PmController::class, 'requirements']);
                Route::get('/pm/usage', [PmController::class, 'usage']);
                Route::get('/plans', [PmController::class, 'plans']);
                Route::get('/plans/{planId}', [PmController::class, 'plan'])->whereNumber('planId');
                Route::put('/plans/{planId}', [PmController::class, 'editPlan'])->whereNumber('planId');
                Route::post('/plans/{planId}/approve', [PmController::class, 'approvePlan'])->whereNumber('planId');
                Route::get('/uploads', [PmController::class, 'uploads']);
                Route::post('/uploads', [PmController::class, 'upload']);
                Route::delete('/uploads/{uploadId}', [PmController::class, 'deleteUpload'])->whereNumber('uploadId');

                // 第 3 批：设计级原型
                Route::post('/pm/prototype', [PrototypeController::class, 'start']);
                Route::get('/prototypes', [PrototypeController::class, 'index']);
                Route::get('/prototypes/{pid}', [PrototypeController::class, 'show'])->whereNumber('pid');
                Route::get('/prototypes/{pid}/shots/{file}', [PrototypeController::class, 'shot'])->whereNumber('pid')->where('file', '[a-z0-9_\-]+\.png');
                Route::post('/prototypes/{pid}/revise', [PrototypeController::class, 'revise'])->whereNumber('pid');
                Route::post('/prototypes/{pid}/approve', [PrototypeController::class, 'approve'])->whereNumber('pid');
                Route::post('/prototypes/{pid}/session', [PrototypeController::class, 'session'])->whereNumber('pid');

                // 第 4 批 a：代码生成流水线 + 版本
                Route::post('/pipeline/start', [PipelineController::class, 'start']);
                Route::get('/pipeline', [PipelineController::class, 'show']);
                Route::get('/pipeline/{runId}', [PipelineController::class, 'run'])->whereNumber('runId');
                Route::post('/pipeline/{runId}/rerun', [PipelineController::class, 'rerun'])->whereNumber('runId');
                Route::post('/pipeline/{runId}/cancel', [PipelineController::class, 'cancel'])->whereNumber('runId');
                // 自检通过后停在「待确认发布」，管理员确认才部署（审计 Z-094）
                Route::post('/pipeline/{runId}/publish', [PipelineController::class, 'publish'])->whereNumber('runId');
                Route::get('/versions', [PipelineController::class, 'versions']);
                Route::get('/versions/{vid}', [PipelineController::class, 'version'])->whereNumber('vid');
                Route::get('/versions/{vid}/export', [PipelineController::class, 'export'])->whereNumber('vid');
            });
            Route::get('/settings/models', [SettingsController::class, 'models']);
            Route::put('/settings/models', [SettingsController::class, 'putModels']);
        });
    });
});
