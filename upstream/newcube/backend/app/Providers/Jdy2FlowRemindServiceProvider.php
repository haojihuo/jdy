<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2FlowRemindController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件（需求 4 流转设置）：提醒入口，中间件与上游 approval-runtime 同一组。由 patches.d/99z-zzz-r4-flow.mjs 注册。 */
class Jdy2FlowRemindServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready', 'subscription.write.guard'])
            ->prefix('api/v1')->group(function (): void {
                Route::post('/approval-runtime/instances/{id}/remind', [Jdy2FlowRemindController::class, 'remind'])->whereNumber('id');
            });
    }
}
