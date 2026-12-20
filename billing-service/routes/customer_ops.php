<?php

use App\Billing\CustomerOps\CustomerOpsController as C;
use App\Billing\CustomerOps\RequireCustopsOpsToken;
use Illuminate\Support\Facades\Route;

/*
 * Y2 客户运维动作（契约 product/24 Y2）：custops-service 复核通过后调的最小内部接口。由 routes/api.php 末尾一行 require 进来（已在 /api 前缀下）。
 * 口令 X-Custops-Ops-Token（RequireCustopsOpsToken）；写接口必须带 Idempotency-Key（custops 用 cs-ops-<运维单号>），同键重放返回第一次的结果。
 *   GET  /api/v1/internal/billing/customer-ops/catalog          可选版本 / 资源包 / 可赠送计量项（运维页签下拉）
 *   GET  /api/v1/internal/billing/customer-ops/{cid}/state      订阅与冻结现状
 *   POST /api/v1/internal/billing/customer-ops/{cid}/freeze     {frozen, scope: auto_deduct|overage|all, reason}
 *   POST /api/v1/internal/billing/customer-ops/{cid}/extend     {days 1–366, kind: EXTEND|GIFT_DAYS, reason}
 *   POST /api/v1/internal/billing/customer-ops/{cid}/grant      {meter, qty, valid_days} 或 {pack_code, valid_days?}
 *   POST /api/v1/internal/billing/customer-ops/{cid}/edition    {edition_code, expires_at?: Y-m-d, cycle?: MONTH|YEAR}
 */
Route::prefix('v1/internal/billing/customer-ops')->middleware([RequireCustopsOpsToken::class, 'throttle:billing-internal'])->group(function (): void {
    Route::get('/catalog', [C::class, 'catalog']);
    Route::get('/{cid}/state', [C::class, 'state'])->where('cid', '[1-9][0-9]{0,17}');
    Route::post('/{cid}/{op}', [C::class, 'execute'])->where('cid', '[1-9][0-9]{0,17}')->whereIn('op', ['freeze', 'extend', 'grant', 'edition']);
});
