<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// 健康检查：只说服务和库通不通、口令配没配、字典入库没有，不带任何业务数据
Route::get('/health', function () {
    $db = true;
    $perms = 0;
    try {
        $perms = (int) DB::table('ops_permissions')->whereNull('deprecated_at')->count();
    } catch (Throwable) {
        $db = false;
    }

    return response()->json([
        'status' => $db ? 'ok' : 'degraded',
        'service' => config('app.name'),
        'db' => $db,
        'gateway_token_configured' => config('ops.gateway_token') !== '',
        'internal_token_configured' => config('ops.internal_token') !== '',
        'verify_secret_configured' => config('ops.verify_secret') !== '',
        'permissions' => $perms,
    ], $db ? 200 : 503);
});

Route::get('/', fn () => response()->json(['service' => config('app.name')]));
