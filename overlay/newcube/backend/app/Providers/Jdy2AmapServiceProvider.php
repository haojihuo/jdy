<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2AmapController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * 高德地图：配置和转发（overlay 新增文件），由 AiBridgeServiceProvider::register() 带起。
 * ops/config/amap* 落在 Jdy2PlatformRouteGuard 的 ops/config 规则里（平台管理员），权限点 ops:system:config:view / edit。
 * 转发那条不挂登录中间件：高德脚本带不了 Authorization，控制器认登录后发的短期通行 Cookie。
 */
class Jdy2AmapServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // 配置缓存是旧的（没有这一段）时直接读文件，不用重建缓存
        if (! is_array($this->app['config']->get('jdy2_amap'))) {
            $this->app['config']->set('jdy2_amap', require base_path('config/jdy2_amap.php'));
        }
    }

    public function boot(): void
    {
        Route::middleware(['api', 'users.service.token.auth'])->prefix('api/v1')->group(function (): void {
            Route::get('/amap/config', [Jdy2AmapController::class, 'config']);
            Route::get('/ops/config/amap', [Jdy2AmapController::class, 'show']);
            Route::post('/ops/config/amap', [Jdy2AmapController::class, 'save']);
            Route::post('/ops/config/amap/clear', [Jdy2AmapController::class, 'clear']);
            Route::post('/ops/config/amap/test', [Jdy2AmapController::class, 'test']);
        });
        Route::middleware('api')->get('/api/v1/amap/_AMapService/{path}', [Jdy2AmapController::class, 'proxy'])->where('path', '[A-Za-z0-9/_]{1,64}');
    }
}
