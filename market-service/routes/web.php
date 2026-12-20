<?php

use App\Modules\Core\Services\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

// 健康检查：只说服务和库通不通、口令配没配、开关状态，不带任何业务数据
Route::get('/health', function () {
    $db = true;
    $seeded = false;
    try {
        DB::select('SELECT 1');
        $seeded = DB::table('mkt_categories')->exists();
    } catch (Throwable) {
        $db = false;
    }

    return response()->json([
        'status' => $db ? 'ok' : 'degraded',
        'service' => config('app.name'),
        'db' => $db,
        'seeded' => $seeded,
        'gateway_token_configured' => config('market.gateway_token') !== '',
        'internal_token_configured' => config('market.internal_token') !== '',
        'billing_callback_token_configured' => config('market.billing_callback_token') !== '',
        'billing_token_configured' => config('market.billing.token') !== '',
        'installer_token_configured' => config('market.installer.token') !== '',
        'features' => app(Features::class)->all(),
    ], $db ? 200 : 503);
});

Route::get('/', fn () => response()->json(['service' => config('app.name')]));
