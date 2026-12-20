<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    $db = true;
    try {
        DB::select('select 1');
    } catch (Throwable) {
        $db = false;
    }
    $root = (string) config('site.publish_root');
    $fs = is_dir($root) && is_writable($root);

    return response()->json(['status' => $db && $fs ? 'ok' : 'degraded', 'service' => 'site-service', 'db' => $db, 'publish_root' => $fs], $db ? 200 : 503);
});
