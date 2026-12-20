<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2DesignScopeGuard;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（P4 系统搭建权限）：把 Jdy2DesignScopeGuard 挂到改系统结构的写路由上。
 * 挂在路由末尾，排在登录、委托、设计锁等检查之后。由 patches.d/99u-design-scope.mjs 注册。
 */
class Jdy2DesignScopeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $router = $this->app->make(Router::class);
        $this->app->booted(static function () use ($router): void {
            foreach ($router->getRoutes() as $route) {
                $uri = trim($route->uri(), '/');
                if (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) === []) {
                    continue;
                }
                if ($uri === 'api/v1/forms/designer/definitions'
                    || preg_match('#^api/v1/columns/\{[^}]+\}(/|$)#', $uri) === 1
                    || preg_match('#^api/v1/system-apps(/\{[^}]+\}(/columns(/\{[^}]+\}(/(name|move|restore))?)?)?)?$#', $uri) === 1) {
                    $route->middleware(Jdy2DesignScopeGuard::class);
                }
            }
        });
    }
}
