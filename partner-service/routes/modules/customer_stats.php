<?php

/*
 * W3 客户中心统计（product/22 §1 W3、admin-plan/A2 §3.5）。只读、只做计数 / 元数据，不返回正文与联系方式。
 *   内部（X3 / E4：独立统计口令 X-Customer-Stats-Token，RequireStatsToken；custops-service 调）：
 *     GET /api/v1/internal/partner/customer-stats?company_ids=1,2,…（≤200）
 *     GET /api/v1/internal/partner/customer-stats/{cid}/inventory
 *   平台端（网关转发，partner.admin）：
 *     GET /api/v1/partner/admin/customers/{cid}/partner-summary   （= 单企业统计 + 清单，A2 §3.2「服务商与合作」页签）
 */

use App\Modules\CustomerStats\Http\Controllers\CustomerStatsController as C;
use App\Modules\CustomerStats\Http\Middleware\RequireStatsToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/internal/partner/customer-stats')->middleware([RequireStatsToken::class, 'throttle:partner-internal'])->group(function () {
    Route::get('/', [C::class, 'batch']);
    Route::get('{cid}/inventory', [C::class, 'inventory'])->whereNumber('cid');
});

Route::prefix('v1/partner/admin/customers')->middleware('partner.admin')->group(function () {
    Route::get('{cid}/partner-summary', [C::class, 'summary'])->whereNumber('cid');
});
