<?php

/* MS2 · Joint 路由：伙伴端联合组合协议（开关按组合类型在控制器里判：JOINT → joint_bundle，SOLUTION → solution_bundle；退出 / 拒绝不拦）、平台端查看 / 强制终止 */

use App\Modules\Joint\Http\Controllers\JointController as J;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market/partner')->middleware('market.web')->group(function () {
    Route::get('joint-bundles', [J::class, 'index']);
    Route::post('joint-bundles', [J::class, 'save']);
    Route::get('joint-bundles/{no}', [J::class, 'show']);
    Route::post('joint-bundles/{no}/{act}', [J::class, 'act'])->whereIn('act', ['submit', 'agree', 'decline', 'exit', 'terminate']);
});

Route::prefix('v1/market/admin')->middleware('market.admin')->group(function () {
    Route::get('joint-bundles', [J::class, 'adminIndex']);
    Route::get('joint-bundles/{no}', [J::class, 'adminShow']);
    Route::post('joint-bundles/{no}/terminate', [J::class, 'adminTerminate']);
});
