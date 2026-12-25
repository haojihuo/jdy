<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2SystemCloseController as C;
use App\Http\Middleware\Jdy2CustomerOpsToken;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件（系统关闭与删除，契约 product/60）。由 overlay/patches.d/99z-sysclose-company.mjs 注册。 */
class Jdy2SystemCloseServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('/internal/jdy2/system-apps/states', [C::class, 'states']);
            Route::get('/internal/jdy2/system-apps/{id}/activity', [C::class, 'activity'])->whereNumber('id');
            Route::post('/system-apps/{id}/close', [C::class, 'close'])->whereNumber('id');
            Route::post('/system-apps/{id}/reopen', [C::class, 'reopen'])->whereNumber('id');
            Route::post('/system-apps/{id}/destroy', [C::class, 'destroy'])->whereNumber('id');
        });
        Route::middleware(['api', Jdy2CustomerOpsToken::class])->prefix('api/v1/internal/customer-ops')->group(function (): void {
            Route::get('/system-trash', [C::class, 'trashList']);
            Route::get('/system-trash/settings', [C::class, 'settings']);
            Route::post('/system-trash/settings', [C::class, 'saveSettings']);
            Route::get('/companies/{cid}/system-trash/{tid}', [C::class, 'trashShow'])->where(['cid' => '[1-9][0-9]{0,17}', 'tid' => '[1-9][0-9]{0,17}']);
            Route::post('/companies/{cid}/system-trash/{tid}/{op}', [C::class, 'trashAction'])->where(['cid' => '[1-9][0-9]{0,17}', 'tid' => '[1-9][0-9]{0,17}'])->whereIn('op', ['recover', 'extend']);
        });
        // 到期清理命令（契约 §6）由另一份新增文件提供，在就注册
        if ($this->app->runningInConsole() && class_exists(\App\Console\Commands\Jdy2SystemTrashPurge::class)) {
            $this->commands([\App\Console\Commands\Jdy2SystemTrashPurge::class]);
        }
    }
}
