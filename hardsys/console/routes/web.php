<?php

use App\Llm\ModelRegistry;
use App\Research\Search\SearchHub;
use App\Sandbox\SandboxManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

/*
 * /healthz：控制面自身健康（库、模型路由、搜索路数、沙箱配额）。不暴露密钥，只报「配了几家」。
 */
Route::get('/healthz', function (ModelRegistry $models, SearchHub $search, SandboxManager $sandbox) {
    $db = 'ok';
    try {
        DB::select('select 1');
        if (! Schema::hasTable('hs_systems')) {
            $db = 'no-migrations';
        }
    } catch (Throwable $e) {
        $db = 'error';
    }

    $providers = [];
    foreach (['deepseek', 'zhipu', 'kimi', 'ark', 'qwen'] as $p) {
        $providers[$p] = $models->providerConfigured($p);
    }

    $quota = null;
    if ($db === 'ok') {
        try {
            $quota = $sandbox->usage();
        } catch (Throwable) {
            $quota = null;
        }
    }

    return response()->json([
        'status' => $db === 'ok' ? 'ok' : 'degraded',
        'service' => config('app.name'),
        'db' => $db,
        'llm_providers' => $providers,
        'llm_models' => count($models->models()),
        'llm_stages' => count($models->stages()),
        'search_providers' => $search->providerNames(),
        'sandbox_driver' => config('hardsys.sandbox.driver'),
        'sandbox_quota' => $quota,
        'time' => now()->toIso8601String(),
    ]);
});

Route::get('/', fn () => response()->json(['service' => config('app.name'), 'health' => '/healthz']));
