<?php

namespace App\Providers;

use App\Http\Controllers\Api\V1\Jdy2WeixinBindController as C;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（契约 product/31）：公众号绑定向导的网关路由。由 99r-weixin-bind.mjs 注册到 bootstrap/providers.php。
 * 在上游的 /weixin/{path?} 之前登记，所以这些路径走这里，其余 weixin 接口照旧。
 * 管理接口的中间件与上游 weixin 接口同一组；路径写死在白名单里，多余的路径继续落到上游（company-service 回 404）。
 */
class Jdy2WeixinBindServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // 三个公开接口各有各的限频计数。h5-entry 是每个员工从公众号进来都要问一次的，同一办公室共用出口 IP，给得宽
        Route::middleware('api')->prefix('api/v1/weixin')->group(function (): void {
            Route::get('/h5-entry', [C::class, 'h5Entry'])->middleware('throttle:300,1,jdy2-wx-entry:');
            Route::get('/bind/test-entry', [C::class, 'testEntry'])->middleware('throttle:30,1,jdy2-wx-test:');
            Route::post('/bind/test-confirm', [C::class, 'testConfirm'])->middleware('throttle:30,1,jdy2-wx-confirm:');
        });

        Route::middleware(['api', 'users.service.token.auth', 'ensure.company.active', 'ensure.tenant.db.ready', 'subscription.write.guard'])
            ->prefix('api/v1/weixin')
            ->group(function (): void {
                Route::match(['GET', 'DELETE'], '/bind', [C::class, 'manage']);
                Route::get('/bind/{path}', [C::class, 'manage'])->where('path', 'menu|test-ticket/[0-9a-f]{64}');
                Route::post('/bind/{path}', [C::class, 'manage'])->where('path', 'account|credentials|domain-file|menu|menu/restore|test-ticket|login');
            });
    }
}
