<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2CubeActorGuard;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（契约 product/37 · 6.8）：给 api/v1 下所有会写的路由追加 Jdy2CubeActorGuard。
 * 追加在路由自己的中间件之后（同 Jdy2FormsGuardServiceProvider），所以进来时已经过了登录、企业状态、可搭建范围。
 * 挂在全部写路由上，而不是只挂那四个：上游以后新增的写接口，AI 默认也点不动。
 */
class Jdy2CubeServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->app->booted(function (): void {
            foreach ($this->app->make(Router::class)->getRoutes() as $route) {
                // AI 转发路由（含 GET）也挂上：网关开关关着时 cube-build 整组拦掉（S11-4）
                $uri = trim($route->uri(), '/');
                if (str_starts_with($uri, 'api/v1/') && (array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [] || str_starts_with($uri, 'api/v1/ai-generator/'))) {
                    $route->middleware(Jdy2CubeActorGuard::class);
                }
            }
        });
    }
}
