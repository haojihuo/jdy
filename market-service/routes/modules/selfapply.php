<?php

/* MS2 · SelfApply 路由：伙伴自助申请上架资格（feature:self_apply 只拦写）、平台审核 */

use App\Modules\SelfApply\Http\Controllers\SelfApplyController as A;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market/partner')->middleware(['market.web', 'feature:self_apply'])->group(function () {
    Route::get('apply', [A::class, 'mine']);
    Route::post('apply', [A::class, 'store']);
    Route::post('apply/{no}/withdraw', [A::class, 'withdraw']);
});

Route::prefix('v1/market/admin')->middleware(['market.admin', 'feature:self_apply'])->group(function () {
    Route::get('applications', [A::class, 'adminIndex']);
    Route::get('applications/{no}', [A::class, 'adminShow']);
    Route::post('applications/{no}/review', [A::class, 'review']);
});
