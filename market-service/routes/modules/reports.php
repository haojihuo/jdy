<?php

/* MA · Reports 路由：平台市场报表 */

use App\Modules\Reports\Http\Controllers\ReportController as R;
use Illuminate\Support\Facades\Route;

Route::prefix('v1/market/admin/reports')->middleware('market.admin')->group(function () {
    Route::get('overview', [R::class, 'overview']);
    Route::get('funnel', [R::class, 'funnel']);
    Route::get('ranking', [R::class, 'ranking']);
});
