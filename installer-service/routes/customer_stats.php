<?php

/*
 * W3 客户中心统计（product/22 §1 W3、admin-plan/A2 §3.5）。由 routes/api.php 末尾 require（已在 api 组、/api 前缀下）。
 * 只读、只做计数 / 元数据；口令：X3 / E4 起只认独立统计口令 X-Customer-Stats-Token（RequireStatsToken，强制）。
 *   GET /api/v1/internal/installer/customer-stats?company_ids=1,2,…（≤200）
 *   GET /api/v1/internal/installer/customer-stats/{cid}/inventory
 */

use App\CustomerStats\CustomerStatsController as C;
use App\CustomerStats\RequireStatsToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/internal/installer/customer-stats')->middleware(RequireStatsToken::class)->group(function () {
    Route::get('/', [C::class, 'batch']);
    Route::get('{cid}/inventory', [C::class, 'inventory'])->whereNumber('cid');
});
