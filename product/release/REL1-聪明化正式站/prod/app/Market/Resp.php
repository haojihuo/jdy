<?php

namespace App\Market;

use Illuminate\Http\JsonResponse;

/** 市场内部口统一回包 {code, message, data}（契约 15 §2） */
final class Resp
{
    public static function ok(mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => '', 'data' => $data], $status);
    }

    public static function error(string $code, string $message, int $status, mixed $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status);
    }
}
