<?php

use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);

Route::get('/', function () {
    return response()->json([
        'service' => config('app.name'),
        'health' => '/health',
        'api_prefix' => '/api/v1',
        'hint' => 'UI is vueweb basic-settings/data-factory; leftover SPA /data-factory/ is frozen. flows API at GET /api/v1/flows',
    ]);
});