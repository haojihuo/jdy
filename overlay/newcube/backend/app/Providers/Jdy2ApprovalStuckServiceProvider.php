<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2ApprovalStuckController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件（P4 审批兜底）：处理走不动的审批单，中间件与上游 approval-flows 同一组。由 patches.d/99y-approval-otherwise.mjs 注册。 */
class Jdy2ApprovalStuckServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready', 'subscription.write.guard'])
            ->prefix('api/v1')->group(function (): void {
                Route::get('/approval-flows/stuck', [Jdy2ApprovalStuckController::class, 'index']);
                Route::post('/approval-flows/stuck/{id}/resolve', [Jdy2ApprovalStuckController::class, 'resolve'])->whereNumber('id');
            });
    }
}
