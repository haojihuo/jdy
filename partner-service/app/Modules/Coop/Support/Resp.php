<?php

namespace App\Modules\Coop\Support;

use Illuminate\Http\JsonResponse;

final class Resp
{
    public static function ok(mixed $data = null, string $message = 'ok'): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => $message, 'data' => $data], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
