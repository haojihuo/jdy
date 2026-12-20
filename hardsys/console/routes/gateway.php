<?php

use App\Http\Controllers\GatewayController;
use App\Http\Controllers\Internal\SdkController;
use Illuminate\Support\Facades\Route;

/*
 * 写死系统网关路由（不走 web / api 中间件组，见 bootstrap/app.php）。
 *
 *  对外（经 5174 前端站点 nginx）：
 *    GET  /_hs/auth                 nginx auth_request 子请求（internal）
 *    GET  /hs/{slug}/_hs/enter      一次性码 → 会话 cookie → 302 /hs/{slug}/
 *    POST /hs/{slug}/_hs/logout
 *  对内（nginx 监听 unix socket，只挂进沙箱；fastcgi_param HS_INTERNAL_CHANNEL=1）：
 *    /internal/v1/*                 服务账号 Bearer + scope
 */
Route::get('/_hs/auth', [GatewayController::class, 'auth']);
Route::get('/hs/{slug}/_hs/enter', [GatewayController::class, 'enter'])->where('slug', '[a-z][a-z0-9-]{1,19}');
Route::post('/hs/{slug}/_hs/logout', [GatewayController::class, 'logout'])->where('slug', '[a-z][a-z0-9-]{1,19}');

Route::prefix('internal/v1')->middleware('hs.service')->group(function (): void {
    Route::get('/whoami', [SdkController::class, 'whoami']);
    Route::get('/users', [SdkController::class, 'users']);
    Route::get('/org/tree', [SdkController::class, 'orgTree']);
    Route::get('/perms/resolve', [SdkController::class, 'resolvePerms']);
    // 公共能力：签名已定，控制面暂回 501（第 4 批 b 接实现）
    Route::post('/notify', [SdkController::class, 'notify']);
    Route::post('/approvals/start', [SdkController::class, 'startApproval']);
    Route::get('/approvals/tasks', [SdkController::class, 'tasks']);
    Route::post('/approvals/tasks/{task}/act', [SdkController::class, 'actTask'])->where('task', '[A-Za-z0-9_-]{1,64}');
});
