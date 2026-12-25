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
    public function register(): void
    {
        // jdy2-tryrun：换角色试用的几个口从这里挂上，不写进 bootstrap/providers.php。那个文件要重建配置缓存才生效，会把 .env 里别人还没生效的改动一起带上线
        $this->app->register(Jdy2TryRunServiceProvider::class);
    }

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
