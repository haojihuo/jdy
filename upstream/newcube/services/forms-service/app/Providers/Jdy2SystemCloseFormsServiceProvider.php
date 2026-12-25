<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2SystemReferencesController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件（系统关闭与删除，契约 product/60）。由 overlay/patches.d/99z-sysclose-runtime.mjs 注册。 */
class Jdy2SystemCloseFormsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->get('/internal/jdy2/system-references', Jdy2SystemReferencesController::class);
    }
}
