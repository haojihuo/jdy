<?php

namespace App\Providers;

use App\Http\Controllers\Weixin\Jdy2WeixinBindController as C;
use App\Http\Middleware\EnsureWeixinServiceEdit;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * jdy2 overlay 新增文件（契约 product/31）：公众号绑定向导的路由。由 overlay/patches.d/99r-weixin-bind.mjs 注册到 bootstrap/providers.php。
 */
class Jdy2WeixinBindServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Route::middleware('api')->prefix('api/v1')->group(function (): void {
            Route::get('/weixin/h5-entry', [C::class, 'h5Entry']);
            Route::get('/weixin/bind/test-entry', [C::class, 'testEntry']);
            Route::post('/weixin/bind/test-confirm', [C::class, 'testConfirm']);
            Route::post('/internal/weixin-bind/gate', [C::class, 'gate']);

            Route::middleware(EnsureWeixinServiceEdit::class)->prefix('weixin/bind')->group(function (): void {
                Route::get('/', [C::class, 'show']);
                Route::delete('/', [C::class, 'destroy']);
                Route::post('/account', [C::class, 'account']);
                Route::post('/credentials', [C::class, 'credentials']);
                Route::post('/domain-file', [C::class, 'domainFile']);
                Route::get('/menu', [C::class, 'menu']);
                Route::post('/menu', [C::class, 'publishMenu']);
                Route::post('/menu/restore', [C::class, 'restoreMenu']);
                Route::post('/test-ticket', [C::class, 'issueTicket']);
                Route::get('/test-ticket/{ticket}', [C::class, 'ticketStatus']);
                Route::post('/login', [C::class, 'login']);
            });
        });
    }
}
