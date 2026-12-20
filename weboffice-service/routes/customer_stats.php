<?php

/*
 * W3 客户统计（product/22 §1 W3、admin-plan/A2 §3.5）：由 routes/api.php 末尾 require，已在 /api 前缀与 api 中间件组里。
 * 不挂 gateway.context：调用方 custops-service 是服务、跨企业批量取数。网关只转发 /api/v1/weboffice/*，
 * /api/v1/internal/weboffice/* 浏览器够不着。口令：X3 / E4 起只认独立统计口令 X-Customer-Stats-Token（JDY2_CUSTOMER_STATS_TOKEN；网关口令会被网关自动附带，不能用），强制验，不受 GATEWAY_TOKEN_ENFORCE 影响。
 */

use App\CustomerStats\CustomerStatsController;
use App\CustomerStats\RequireStatsToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/internal/weboffice/customer-stats')->middleware([RequireStatsToken::class, 'throttle:600,1'])->group(function (): void {
    Route::get('/', [CustomerStatsController::class, 'stats']);
    Route::get('/{cid}/inventory', [CustomerStatsController::class, 'inventory'])->where('cid', '[1-9][0-9]{0,17}');
});
