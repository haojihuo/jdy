<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\BridgeEventsController;
use App\Http\Controllers\SsoController;
use App\Http\Controllers\TenantsController;
use Illuminate\Support\Facades\Route;

/*
 * 公网路径 = /bridge-api + 这里的路径（5174 nginx 去前缀反代到 127.0.0.1:9216）。
 * api 组没有 CSRF / session，落地 POST 表单直接进。
 */

// 审计 Z-158：匿名的 /health 只回状态；运行开关、密钥是否已配置挪到 /admin/health（要内部口令）
Route::get('/health', fn () => response()->json(['status' => 'ok']));
Route::get('/', fn () => response()->json(['service' => config('app.name')]));

// A / B / C：登录互通
Route::middleware('throttle:sso')->group(function (): void {
    Route::post('/sso/landing', [SsoController::class, 'landingPost']);
    Route::get('/sso/landing', [SsoController::class, 'landingGet']);
    Route::post('/sso/redeem', [SsoController::class, 'redeem']);
    Route::match(['get', 'post'], '/sso/outbound', [SsoController::class, 'outbound']);
});

// D：系统间调用（HMAC）
Route::middleware(['throttle:peer', 'peer.hmac'])->prefix('bridge/v1')->group(function (): void {
    Route::get('/ping', [BridgeEventsController::class, 'ping']);
    // 契约 v1.1 §4b 机构自助开通
    Route::post('/tenants/match', [TenantsController::class, 'match']);
    Route::post('/tenants/search', [TenantsController::class, 'search']);
    Route::post('/tenants/bind', [TenantsController::class, 'bind']);
    Route::post('/tenants/provision', [TenantsController::class, 'provision']);
    Route::post('/events', [BridgeEventsController::class, 'events']);
});

// 排障（内部口令）
// 审计 Z-096：这两组经 /bridge-api/ 公网可达，只靠一把静态口令 → 加限流（口令错的另有按 IP 的失败次数限制，见 RequireInternalToken）
Route::middleware(['throttle:admin', 'internal'])->prefix('admin')->group(function (): void {
    Route::get('/health', [AdminController::class, 'health']);
    Route::get('/diff', [AdminController::class, 'diff']);
    Route::get('/events', [AdminController::class, 'events']);
    Route::get('/tenants', [AdminController::class, 'tenants']);
    Route::get('/tenant-plans', [AdminController::class, 'tenantPlans']);
    Route::post('/tenants', [AdminController::class, 'linkTenant']);
    Route::post('/members/pin', [AdminController::class, 'pin']);
    // 复核 R2-04：事件不能自动建立 / 改指的成员关联，在这里人工确认
    Route::get('/members/pending', [AdminController::class, 'pendingMembers']);
    Route::post('/members/map', [AdminController::class, 'mapMember']);
});

// 网关 overlay（套餐中心 / 只读守卫）→ 本服务：同一把内部口令（契约 v1.2 §4.5 TENANT_PLAN 的执行侧）
Route::middleware(['throttle:internal', 'internal'])->prefix('internal')->group(function (): void {
    Route::get('/tenant-plan', [AdminController::class, 'tenantPlan']);
});
