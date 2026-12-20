<?php

use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'service' => config('app.name'),
        'public_base' => config('survey.public_base'),
    ]);
});

Route::get('/', fn () => response()->json(['service' => config('app.name')]));
