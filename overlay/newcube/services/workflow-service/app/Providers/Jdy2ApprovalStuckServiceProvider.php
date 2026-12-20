<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2ApprovalStuckController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件（P4 审批兜底）。由 patches.d/99y-approval-otherwise.mjs 注册。 */
class Jdy2ApprovalStuckServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('/approval-flows/stuck', [Jdy2ApprovalStuckController::class, 'index']);
            Route::post('/approval-flows/stuck/{id}/resolve', [Jdy2ApprovalStuckController::class, 'resolve'])->whereNumber('id');
        });
    }
}
