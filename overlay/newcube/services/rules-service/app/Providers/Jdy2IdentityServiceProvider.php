<?php

namespace App\Providers;

use App\Http\Middleware\Jdy2InternalServiceToken;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（审计修复 Z-036）：给 rules-service 挂上服务间口令检查（全局中间件）。
 * providers.php 里的一行注册由 overlay/patches.d/20-identity.mjs 打上；上游的路由和控制器都不动。
 * rules-service 自己不调别的服务，所以不需要「出站带口令」那一半。
 */
class Jdy2IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'prependMiddleware')) {
            $kernel->prependMiddleware(Jdy2InternalServiceToken::class);
        }
    }
}
