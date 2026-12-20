<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2FormRulesController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay（第四波 Z2，表单校验规则）：网关路由。bootstrap/providers.php 加一行（patches.d/99-form-rules.mjs）。
 *
 *   GET    /api/v1/forms/rules?system_id&column_id
 *   GET    /api/v1/forms/rules/source-fields?system_id&column_id&field
 *   POST   /api/v1/forms/rules                 PATCH /api/v1/forms/rules/{id}      DELETE /api/v1/forms/rules/{id}
 *   PUT    /api/v1/forms/rules/order           POST  /api/v1/forms/rules/dry-run
 *
 * 中间件和上游表单设计器接口同一组（登录、企业状态、租户库）；写接口再加「套餐到期只读」写守卫。
 * 权限判定在控制器里（设计器维护权限 + 该应用可搭建），见 Jdy2FormRulesController。
 * 实例提交时的规则校验在 forms-service（FormRulesGuard），422 FORM_RULE_VIOLATION 由上游 FormsEngineController 原样转回。
 */
class Jdy2FormRulesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $base = ['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready'];

        Route::middleware($base)->prefix('api/v1')->group(function (): void {
            Route::get('/forms/rules', [Jdy2FormRulesController::class, 'index']);
            Route::get('/forms/rules/source-fields', [Jdy2FormRulesController::class, 'sourceFields']);
            Route::post('/forms/rules/dry-run', [Jdy2FormRulesController::class, 'dryRun']);
        });

        Route::middleware(array_merge($base, ['subscription.write.guard']))->prefix('api/v1')->group(function (): void {
            Route::post('/forms/rules', [Jdy2FormRulesController::class, 'store']);
            Route::put('/forms/rules/order', [Jdy2FormRulesController::class, 'reorder']);
            Route::patch('/forms/rules/{id}', [Jdy2FormRulesController::class, 'update'])->where('id', '[0-9a-z]{1,32}');
            Route::delete('/forms/rules/{id}', [Jdy2FormRulesController::class, 'destroy'])->where('id', '[0-9a-z]{1,32}');
        });
    }
}
