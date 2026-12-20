<?php

use App\Http\Controllers\LeadAdminController;
use Illuminate\Support\Facades\Route;

/*
 * 官网「没送达的留言」（G4 2026-12-19）：企业端 /api/v1/website/leads/*（网关 WebsiteBridge 原样转发）。
 * 由 routes/api.php 末尾自动 require（S1-接口 §7）。不过 site.feature：降级以后也要能把留言找回来。
 */
Route::prefix('v1/website')->middleware(['site.tenant', 'site.site'])->group(function (): void {
    Route::get('/leads/undelivered', [LeadAdminController::class, 'undelivered']);
    Route::post('/leads/{id}/retry', [LeadAdminController::class, 'retry'])->where('id', '[0-9]{1,18}');
    Route::post('/leads/{id}/dismiss', [LeadAdminController::class, 'dismiss'])->where('id', '[0-9]{1,18}');
});
