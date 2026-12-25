<?php

namespace App\Providers;

use App\Console\Commands\Jdy2SandboxSweep;
use App\Http\Controllers\Jdy2TryRunController;
use App\Http\Middleware\Jdy2SandboxInternalToken;
use App\Http\Middleware\Jdy2TryRunToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件（AI 换角色试用）：沙箱登记只读查询 + 试用间专用口。由 Jdy2SandboxServiceProvider 挂上。 */
class Jdy2TryRunServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([Jdy2SandboxSweep::class]);
        }
        Route::middleware(['api', Jdy2SandboxInternalToken::class])->prefix('api/v1/internal/jdy2')->group(function (): void {
            // 只读：计费判断「是不是沙箱、拆了没有」也用它，不受试用开关影响，关着时收尾也要查得到
            Route::get('/sandbox-companies/{id}', [Jdy2TryRunController::class, 'show'])->where('id', '[1-9][0-9]{0,17}');
            Route::get('/sandbox-companies/by-delegation/{delegationId}', [Jdy2TryRunController::class, 'byDelegation'])->where('delegationId', '[1-9][0-9]{0,17}');

            Route::middleware(Jdy2TryRunToken::class)->group(function (): void {
                Route::post('/sandbox-companies/{id}/test-staff', [Jdy2TryRunController::class, 'staff'])->where('id', '[1-9][0-9]{0,17}');
                Route::post('/sandbox-companies/{id}/open-system', [Jdy2TryRunController::class, 'open'])->where('id', '[1-9][0-9]{0,17}');
                Route::get('/tryrun/org-gaps', [Jdy2TryRunController::class, 'orgGaps']);
            });
        });
    }
}
