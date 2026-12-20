<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2LaunchController;
use App\Http\Middleware\InjectLaunchMenu;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 上线准备（overlay 新增文件，product/32 C1）。由 AiBridgeServiceProvider::register() 带起，写法同 Jdy2ConfigChangeServiceProvider。
 *   GET    /api/v1/ops/launch                         清单（平台企业超管 / 管理员都能看，没有密钥）
 *   PUT    /api/v1/ops/launch/{item}                  填写（以下只有超管，且要本人二次验证）
 *   POST   /api/v1/ops/launch/{item}/test|preview|disable
 *   POST / DELETE /api/v1/ops/launch/reviewer         审核岗加人 / 移出
 */
class Jdy2LaunchServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1/ops/launch')->group(function (): void {
            Route::get('/', [Jdy2LaunchController::class, 'index']);
            Route::match(['post', 'delete'], '/reviewer', [Jdy2LaunchController::class, 'reviewer']);
            Route::put('/{item}', [Jdy2LaunchController::class, 'save'])->where('item', '[A-Z_]{3,32}');
            Route::post('/{item}/{action}', [Jdy2LaunchController::class, 'act'])->where('item', '[A-Z_]{3,32}')->where('action', 'test|preview|disable');
        });
        $this->app->booted(function (): void {
            $router = $this->app->make(Router::class);
            $api = array_values(array_filter($router->getMiddlewareGroups()['api'] ?? [], static fn ($m): bool => $m !== InjectLaunchMenu::class));
            $api[] = InjectLaunchMenu::class;
            $router->middlewareGroup('api', $api);
        });
    }
}
