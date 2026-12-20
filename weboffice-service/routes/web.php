<?php

use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'service' => config('app.name'),
        'wps_app_configured' => config('weboffice.app_id') !== '' && config('weboffice.app_secret') !== '',
        'public_base' => config('weboffice.public_base'),
    ]);
});

Route::get('/', fn () => response()->json(['service' => config('app.name'), 'callback' => '/v3/3rd/files/{file_id}']));
