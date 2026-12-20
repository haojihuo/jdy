<?php

use App\Sources\SourceRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// 健康检查：只说服务和库通不通、口令配没配、接入了几个源，不带任何业务数据
Route::get('/health', function (SourceRegistry $sources) {
    $db = true;
    try {
        DB::select('SELECT 1');
        DB::table('cs_snapshot_runs')->limit(1)->get();
    } catch (Throwable) {
        $db = false;
    }
    $configured = count(array_filter($sources->names(), fn ($s) => $sources->configured($s)));

    return response()->json([
        'status' => $db ? 'ok' : 'degraded',
        'service' => config('app.name'),
        'db' => $db,
        'gateway_token_configured' => config('custops.gateway_token') !== '',
        'log_service_configured' => config('custops.log.url') !== '' && config('custops.log.token') !== '',
        'sources_configured' => $configured,
        'sources_total' => count($sources->names()),
    ], $db ? 200 : 503);
});

Route::get('/', fn () => response()->json(['service' => config('app.name')]));
