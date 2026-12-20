<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// 健康检查：只说服务和库通不通、口令配没配、开关状态，不带任何业务数据
Route::get('/health', function () {
    $db = true;
    $seeded = false;
    try {
        DB::select('SELECT 1');
        $seeded = DB::table('pt_capabilities')->exists();
    } catch (Throwable) {
        $db = false;
    }

    return response()->json([
        'status' => $db ? 'ok' : 'degraded',
        'service' => config('app.name'),
        'db' => $db,
        'seeded' => $seeded,
        'gateway_token_configured' => config('partner.gateway_token') !== '',
        'internal_token_configured' => config('partner.internal_token') !== '',
        'billing_token_configured' => config('partner.billing.internal_token') !== '',
        'delegation_enabled' => (bool) config('partner.delegation_enabled'),
        'sandbox_enabled' => (bool) config('partner.sandbox_enabled'),
    ], $db ? 200 : 503);
});

// 运维页用（product/32 C1）：发信邮箱能不能用。只回状态码
Route::get('/ready/mail', function () {
    $ok = app(\App\Modules\Core\Services\LaunchService::class)->mailReady();

    return response()->json(['ready' => $ok], $ok ? 200 : 424);
});

Route::get('/', fn () => response()->json(['service' => config('app.name')]));
