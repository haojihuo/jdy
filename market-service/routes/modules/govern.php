<?php

/*
 * 应用市场管理整理（契约 61）：
 *   /api/v1/market/admin/{product-board, product-requests, product-appeals, todo-summary}   平台「商品管理」「待我处理」
 *   /api/v1/market/partner/{holds/{id}/appeals, appeals/{id}/withdraw}                     伙伴申诉（故意不挂 feature 开关）
 * 权限点由网关按接口路径查（改路径要同时改网关的 jdy2_ops_perm）；这里再查平台管理员、超级管理员、不能批自己的。
 */

use App\Modules\Govern\Http\Controllers\PartnerAppealController as P;
use App\Modules\Govern\Http\Controllers\ProductBoardController as B;
use App\Modules\Govern\Http\Controllers\ProductRequestController as Q;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('product-board', [B::class, 'index']);
    Route::get('product-board/facets', [B::class, 'facets']);
    Route::get('product-board/owners', [B::class, 'owners']);
    Route::get('product-board/{id}', [B::class, 'show'])->whereNumber('id');
    Route::get('product-board/{id}/delete-impact', [B::class, 'deleteImpact'])->whereNumber('id');
    Route::post('product-board/{id}/delete', [B::class, 'delete'])->whereNumber('id');
    Route::post('product-board/{id}/restore', [B::class, 'restore'])->whereNumber('id');
    Route::post('product-board/{id}/emergency-pause', [B::class, 'emergencyPause'])->whereNumber('id');
    Route::post('product-board/{id}/notify-partner', [B::class, 'notifyPartner'])->whereNumber('id');

    Route::get('product-requests', [Q::class, 'index']);
    Route::get('product-requests/options', [Q::class, 'options']);
    Route::post('product-requests', [Q::class, 'store']);
    Route::post('product-requests/preview', [Q::class, 'preview']);
    Route::get('product-requests/{id}', [Q::class, 'show'])->whereNumber('id');
    Route::post('product-requests/{id}/approve', [Q::class, 'approve'])->whereNumber('id');
    Route::post('product-requests/{id}/reject', [Q::class, 'reject'])->whereNumber('id');
    Route::post('product-requests/{id}/withdraw', [Q::class, 'withdraw'])->whereNumber('id');
    Route::post('product-requests/{id}/execute-delete', [Q::class, 'executeDelete'])->whereNumber('id');

    Route::get('product-appeals', [Q::class, 'appeals']);
    Route::post('product-appeals/{id}/accept', [Q::class, 'acceptAppeal'])->whereNumber('id');
    Route::post('product-appeals/{id}/reject', [Q::class, 'rejectAppeal'])->whereNumber('id');
    Route::get('todo-summary', [Q::class, 'summary']);
});

Route::prefix('v1/market/partner')->middleware('market.web')->group(function () {
    Route::post('holds/{holdId}/appeals', [P::class, 'store'])->whereNumber('holdId');
    Route::post('appeals/{id}/withdraw', [P::class, 'withdraw'])->whereNumber('id');
});
