<?php

/* MS2 · Service 路由：买家服务工单（验收 / 驳回 / 取消 / 终止 / 介入）、伙伴服务订单（接单 / 启动 / 提交里程碑 / 终止）、平台裁定 */

use App\Modules\Service\Http\Controllers\ServiceController as S;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market')->middleware('market.web')->group(function () {
    Route::get('services', [S::class, 'index']);
    Route::get('services/{no}', [S::class, 'show']);
    Route::post('services/{no}/{act}', [S::class, 'buyerAct'])->whereIn('act', ['accept', 'reject', 'cancel', 'skip-delegation', 'start', 'terminate', 'respond-terminate', 'intervene']);

    Route::get('partner/service-orders', [S::class, 'partnerIndex']);
    Route::get('partner/service-orders/{no}', [S::class, 'partnerShow']);
    Route::post('partner/service-orders/{no}/{act}', [S::class, 'partnerAct'])->whereIn('act', ['accept', 'reject', 'start', 'submit', 'terminate', 'respond-terminate', 'intervene']);
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('services', [S::class, 'adminIndex']);
    Route::get('services/{no}', [S::class, 'adminShow']);
    Route::post('services/{no}/arbitrate', [S::class, 'arbitrate']);
    Route::post('services/{no}/{act}', [S::class, 'adminAct'])->whereIn('act', ['accept', 'reject', 'start', 'submit', 'terminate', 'respond-terminate', 'intervene']); // 只限平台自营
});
