<?php

/*
 * Y2 客户运维动作（契约 product/24 Y2）：custops-service 复核通过后调的最小内部接口（口令 X-Custops-Ops-Token）。
 *   GET  /api/v1/internal/partner/customer-ops/companies/{cid}/delegations    这家企业进行中的委托单（运维页签「撤销服务商授权」下拉）
 *   POST /api/v1/internal/partner/customer-ops/delegations/{id}/terminate     {company_id, reason, operator_user_id?, ops_request_id?}
 *        = 平台终止（同 /partner/admin/delegations/{id}/terminate）；委托单必须属于 company_id；已终止 = 幂等成功（already=true）。
 */

use App\Modules\CustomerOps\Http\Controllers\CustomerOpsController as C;
use App\Modules\CustomerOps\Http\Middleware\RequireCustopsOpsToken;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/internal/partner/customer-ops')->middleware([RequireCustopsOpsToken::class, 'throttle:partner-internal'])->group(function () {
    Route::get('companies/{cid}/delegations', [C::class, 'delegations'])->whereNumber('cid');
    Route::post('delegations/{id}/terminate', [C::class, 'terminate'])->whereNumber('id');
});
