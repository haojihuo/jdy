<?php

/*
 * W3 客户统计（product/22 §1 W3、admin-plan/A2 §3.5、C0 契约 §2：ai 前缀 /api/v1/ai/internal）：
 * 由 routes/api.php 末尾 require，已在 /api 前缀与 api 中间件组里。
 *
 * 属于「内部分组」：挂 RequireInternalToken（RouteCoverageTest 要求 internal/* 都挂它），再叠 RequireStatsToken——
 * 前者在 atomic.acl_enabled=false（只在 phpunit 里关）时放行，后者无条件验独立统计口令 X-Customer-Stats-Token（X3 / E4，JDY2_CUSTOMER_STATS_TOKEN）、口令没配一律 403。
 * 网关 /api/v1/ai-generator/* 透传时拒绝 internal 段、并丢弃客户端带的 X-Ai-Internal-Token，浏览器够不着。调用方：custops-service。
 */

use App\CustomerStats\CustomerStatsController;
use App\CustomerStats\RequireStatsToken;
use App\Http\Middleware\RequireInternalToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/ai/internal/customer-stats')->middleware([RequireInternalToken::class, RequireStatsToken::class, 'throttle:600,1'])->group(function () {
    Route::get('/', [CustomerStatsController::class, 'stats']);
    Route::get('/{cid}/inventory', [CustomerStatsController::class, 'inventory'])->where('cid', '[1-9][0-9]{0,17}');
    Route::get('/{cid}/tools/{id}', [CustomerStatsController::class, 'tool'])->where('cid', '[1-9][0-9]{0,17}')->whereNumber('id');
});
