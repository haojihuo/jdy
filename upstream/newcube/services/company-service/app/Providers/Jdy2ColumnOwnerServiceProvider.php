<?php

namespace App\Providers;

use App\Http\Controllers\Jdy2NewSystemScopeController;
use App\Http\Middleware\Jdy2ColumnOwnerGuard;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件（P4 系统搭建权限）：栏目写路由加归属核对；新系统加进本人搭建范围的内部入口。由 patches.d/99u-design-scope.mjs 注册。 */
class Jdy2ColumnOwnerServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('api')->post('api/v1/internal/jdy2/system-apps/{id}/claim-build-scope', Jdy2NewSystemScopeController::class)->whereNumber('id');

        $router = $this->app->make(Router::class);
        $this->app->booted(static function () use ($router): void {
            foreach ($router->getRoutes() as $route) {
                if (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== []
                    && preg_match('#^api/v1/system-apps/\{systemAppId\}/columns/\{(id|columnId)\}(/|$)#', trim($route->uri(), '/')) === 1) {
                    $route->middleware(Jdy2ColumnOwnerGuard::class);
                }
            }
        });
    }
}
