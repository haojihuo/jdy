<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);

Route::get('/', function () {
    return response()->json([
        'service' => config('app.name'),
        'role' => 'orchestration',
        'docs' => '/api/v1/orchestrate/demo-order',
    ]);
});
