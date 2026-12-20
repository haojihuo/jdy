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
            'role' => 'orchestration',
            'capability' => config('service.capability', 'orchestration'),
            'timestamp' => now()->toIso8601String(),
        ]);
    }
}
