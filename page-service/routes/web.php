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
        'token_configured' => config('page.internal_token') !== '',
        'runtime' => app(\App\Page\Build\Compiler::class)->runtimeVersion(),
    ], $db ? 200 : 503);
});

Route::get('/', fn () => response()->json(['service' => config('app.name')]));
