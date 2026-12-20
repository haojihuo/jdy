<?php

namespace App\Providers;

use App\Jdy2Io\Http\FormsIoController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（低代码第四波 Z1：Excel 导入导出，契约 product/26 §1 Z1）。
 * 只在 bootstrap/providers.php 加一行（patches.d/98-forms-import-export.mjs）。
 *
 * 新路由都在 /api/v1/forms/instances/ 下，所以 Jdy2FormsGuardServiceProvider 启动后按路径追加的
 * Jdy2FormAccessColumnGuard（权限头的栏目要和 definition 一致）会自动管到；api 组的 Jdy2InternalCallerGuard（服务间口令）同样生效。
 * 上游的计费中间件、幂等中间件只挂在 POST /forms/instances 精确路径上，管不到这里：导入新增记录时由 ImportService 自己查套餐记录数。
 */
class Jdy2FormsIoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (! is_array($this->app['config']->get('jdy2_forms_io'))) {
            $this->app['config']->set('jdy2_forms_io', ['import_enabled' => true, 'export_enabled' => true]);
        }
    }

    public function boot(): void
    {
        // XL：只认网关（带内部口令），直连端口自带权限头不算
        Route::middleware(['api', \App\Http\Middleware\Jdy2IoGatewayOnly::class])->prefix('api/v1/forms/instances')->group(function (): void {
            Route::get('/io-settings', [FormsIoController::class, 'settings']);
            Route::put('/io-settings', [FormsIoController::class, 'saveSettings']);
            Route::get('/io-jobs', [FormsIoController::class, 'listJobs']);
            Route::post('/import/start', [FormsIoController::class, 'start']);
            Route::post('/import/preview', [FormsIoController::class, 'preview']);
            Route::post('/import/commit', [FormsIoController::class, 'commit']);
            Route::post('/import/finish', [FormsIoController::class, 'finish']);
            Route::post('/export', [FormsIoController::class, 'export']);
        });
    }
}
