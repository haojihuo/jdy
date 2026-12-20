<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2SandboxCompaniesController;
use App\Http\Middleware\Jdy2SandboxGuard;
use App\Http\Middleware\Jdy2SandboxInternalToken;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（合作伙伴 G 包）：company-service 的沙箱企业（建 / 销毁内部口 + 全局守卫）。
 * providers.php 里的注册行由 overlay/patches.d/56-partner-sandbox.mjs 打上。
 */
class Jdy2SandboxServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'pushMiddleware')) {
            $kernel->pushMiddleware(Jdy2SandboxGuard::class);
        }

        Route::middleware(['api', Jdy2SandboxInternalToken::class])->prefix('api/v1')->group(function (): void {
            Route::post('/internal/jdy2/sandbox-companies', [Jdy2SandboxCompaniesController::class, 'store']);
            Route::delete('/internal/jdy2/sandbox-companies/{id}', [Jdy2SandboxCompaniesController::class, 'destroy'])->whereNumber('id');
        });
    }
}
