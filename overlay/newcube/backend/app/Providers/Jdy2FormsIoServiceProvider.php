<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2FormsIoController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（低代码第四波 Z1：Excel 导入导出）：网关路由。
 * 在 bootstrap/providers.php 加一行注册（patches.d/98-forms-import-export.mjs）。
 *
 * 中间件和上游表单实例接口同一组（登录、企业状态、租户库、订阅写保护）；
 * 路径都在 /api/v1/forms/instances/ 下，C 包 Jdy2FormsGuardServiceProvider 启动后按路径追加的 Jdy2FormsInstanceScope 会自动管到
 * （definition_id → 真实栏目）。开关在 forms-service（FORMS_IMPORT_ENABLED / FORMS_EXPORT_ENABLED），这里不重复。
 */
class Jdy2FormsIoServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready', 'subscription.write.guard'])
            ->prefix('api/v1/forms/instances')
            ->group(function (): void {
                Route::get('/io-settings', [Jdy2FormsIoController::class, 'settings']);
                Route::put('/io-settings', [Jdy2FormsIoController::class, 'saveSettings']);
                Route::get('/io-jobs', [Jdy2FormsIoController::class, 'jobs']);
                Route::post('/import/start', [Jdy2FormsIoController::class, 'importStart']);
                Route::post('/import/preview', [Jdy2FormsIoController::class, 'importPreview']);
                Route::post('/import/commit', [Jdy2FormsIoController::class, 'importCommit']);
                Route::post('/import/finish', [Jdy2FormsIoController::class, 'importFinish']);
                Route::post('/export', [Jdy2FormsIoController::class, 'export']);
            });
    }
}
