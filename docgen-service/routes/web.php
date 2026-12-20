<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// 健康检查：只说服务和库通不通、内部口令配没配，不带任何业务数据
Route::get('/health', function () {
    $db = true;
    try {
        DB::select('SELECT 1');
    } catch (Throwable) {
        $db = false;
    }

    return response()->json([
        'status' => $db ? 'ok' : 'degraded',
        'service' => config('app.name'),
        'db' => $db,
        'token_configured' => config('docgen.internal_token') !== '',
        // 入站口令单独配了没有（没配时回退到上面那把）；只回是否，不回值
        'gateway_token_configured' => config('docgen.gateway_token') !== '',
        'gateway_token_strict' => (bool) config('docgen.gateway_token_strict'),
    ], $db ? 200 : 503);
});

Route::get('/', fn () => response()->json(['service' => config('app.name')]));
