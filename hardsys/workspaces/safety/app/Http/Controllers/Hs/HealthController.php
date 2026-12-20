<?php

namespace App\Http\Controllers\Hs;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Throwable;

final class HealthController extends Controller
{
    /** 进程活着（控制面部署时轮询这个） */
    public function healthz(): JsonResponse
    {
        return response()->json(['ok' => true, 'slug' => config('hs.slug'), 'time' => now()->toIso8601String()]);
    }

    /** 数据库可用 */
    public function readyz(): JsonResponse
    {
        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            return response()->json(['ok' => false, 'db' => false], 503);
        }

        return response()->json(['ok' => true, 'db' => true]);
    }
}
