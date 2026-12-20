<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json([
            'status' => 'UP',
            'service' => config('app.name'),
            'role' => 'atomic',
            'capability' => config('service.capability', 'unknown'),
            'timestamp' => now()->toIso8601String(),
        ]);
    }
}
