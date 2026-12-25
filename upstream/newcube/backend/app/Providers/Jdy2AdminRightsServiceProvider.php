<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2RevokedGrantsAudit;
use App\Http\Middleware\Jdy2SystemListScope;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（XC 管理员权限）：系统列表按身份过滤、成员授权收回记日志。由 patches.d/99z-xc-admin-rights.mjs 注册。
 */
class Jdy2AdminRightsServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $router = $this->app->make(Router::class);
        $this->app->booted(static function () use ($router): void {
            foreach ($router->getRoutes() as $route) {
                $uri = trim($route->uri(), '/');
                if ($uri === 'api/v1/org/{path?}') {
                    $route->middleware(Jdy2RevokedGrantsAudit::class);
                } elseif (in_array('GET', $route->methods(), true) && in_array($uri, ['api/v1/system-apps', 'api/v1/system-apps/{id}'], true)) {
                    $route->middleware(Jdy2SystemListScope::class);
                }
            }
        });
    }
}
