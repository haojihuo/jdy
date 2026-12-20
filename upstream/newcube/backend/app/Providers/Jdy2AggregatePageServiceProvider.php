<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2AggregatePublishedController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（G5，缺口第 5 项）：聚合页运行态读已发布版 + 取数。
 * 中间件和上游 system-apps/... 那一组相同（登录、企业有效、租户库就绪）。在 bootstrap/providers.php 加一行注册。
 */
class Jdy2AggregatePageServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready'])
            ->prefix('api/v1')->group(function (): void {
                Route::get('/system-apps/{systemAppId}/columns/{columnId}/aggregate/published', [Jdy2AggregatePublishedController::class, 'published'])
                    ->whereNumber('systemAppId')->whereNumber('columnId');
                Route::get('/system-apps/{systemAppId}/columns/{columnId}/aggregate/published/data', [Jdy2AggregatePublishedController::class, 'data'])
                    ->whereNumber('systemAppId')->whereNumber('columnId');
            });
    }
}
