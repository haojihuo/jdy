<?php

use App\Log\Partitions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// 健康检查：只说服务和库通不通、口令配没配、分区够不够，不带任何日志内容
Route::get('/health', function () {
    $db = true;
    $partitions = null;
    $sync = null;
    try {
        DB::select('SELECT 1');
        $partitions = Partitions::status();
        // X1 LG4：汇聚器游标概况（只给计数和最近一次成功时间）
        if (Illuminate\Support\Facades\Schema::hasTable('sync_cursors')) {
            $sync = [
                'sources' => DB::table('sync_cursors')->count(),
                'errors' => DB::table('sync_cursors')->whereNotNull('last_error')->count(),
                'last_ok_at' => DB::table('sync_cursors')->max('last_ok_at'),
            ];
        }
    } catch (Throwable) {
        $db = false;
    }

    return response()->json([
        'status' => $db ? 'ok' : 'degraded',
        'service' => config('app.name'),
        'db' => $db,
        'internal_token_configured' => config('logcenter.internal_token') !== '',
        'gateway_token_configured' => config('logcenter.gateway_token') !== '',
        'source_tokens' => array_values((array) config('logcenter.source_tokens', [])),
        'shared_token_mode' => config('logcenter.shared_token_mode'),
        'sync' => $sync,
        'partitions' => $partitions,
    ], $db ? 200 : 503);
});

Route::get('/', fn () => response()->json(['service' => config('app.name')]));
