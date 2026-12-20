<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// 健康检查：只说服务和库通不通、口令配没配，不带任何业务数据
Route::get('/health', function () {
    $db = true;
    $seeded = false;
    try {
        DB::select('SELECT 1');
        $seeded = DB::table('editions')->where('code', 'FREE')->exists();
    } catch (Throwable) {
        $db = false;
    }

    return response()->json([
        'status' => $db ? 'ok' : 'degraded',
        'service' => config('app.name'),
        'db' => $db,
        'seeded' => $seeded,
        'gateway_token_configured' => config('billing.gateway_token') !== '',
        'internal_token_configured' => config('billing.internal_token') !== '',
        'enforce' => (bool) config('billing.enforce'),
    ], $db ? 200 : 503);
});

// 运维页用（product/32 C1）：有没有能用的付款方式。只回状态码，不说是哪几种、不带任何资料
Route::get('/ready/{what}', function (string $what) {
    $on = array_filter(app(\App\Billing\Payments\ChannelRegistry::class)->status());
    unset($on['ADMIN_CREDIT']);
    if ($what === 'pay-online') {
        unset($on['BANK_TRANSFER']);
    }

    return response()->json(['ready' => $on !== []], $on !== [] ? 200 : 424);
})->whereIn('what', ['pay', 'pay-online']);

Route::get('/', fn () => response()->json(['service' => config('app.name')]));
