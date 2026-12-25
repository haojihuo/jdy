<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2SystemCloseController as C;
use App\Http\Middleware\EnforceMarketLicense;
use App\Http\Middleware\Jdy2ClosedSystemGate;
use App\Http\Middleware\Jdy2DesignScopeGuard;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/** jdy2 overlay 新增文件（系统关闭与删除，契约 product/60）。由 overlay/patches.d/99z-sysclose-gateway.mjs 注册。 */
class Jdy2SystemCloseGatewayServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 中间件和上游 system-apps 那一组相同，末尾加搭建范围核对
        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready', 'subscription.write.guard', Jdy2DesignScopeGuard::class])
            ->prefix('api/v1/system-apps/{id}')->group(function (): void {
                Route::get('/close-impact', [C::class, 'impact'])->whereNumber('id');
                Route::post('/close', [C::class, 'close'])->whereNumber('id');
                Route::post('/reopen', [C::class, 'reopen'])->whereNumber('id');
                Route::post('/destroy', [C::class, 'destroy'])->whereNumber('id');
            });

        Route::pushMiddlewareToGroup('api', Jdy2ClosedSystemGate::class);
        // 紧跟在市场授权闸门后面：那时登录、委托这些都核过了。本 Provider 注册在 MarketBridge 之后，它的 booted 先跑完
        $this->app->booted(static fn () => self::place(app(Router::class)));
    }

    public static function place(Router $router): void
    {
        $p = array_values(array_filter($router->middlewarePriority, static fn ($m): bool => $m !== Jdy2ClosedSystemGate::class));
        $at = array_search(EnforceMarketLicense::class, $p, true);
        array_splice($p, $at === false ? count($p) : (int) $at + 1, 0, [Jdy2ClosedSystemGate::class]);
        $router->middlewarePriority = $p;
    }
}
