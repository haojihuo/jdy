<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

/** 统一返回 {code, message, data}（与 billing / partner 一致；C0 §4.1） */
final class Api
{
    public static function ok(mixed $data = null, string $message = 'ok', int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => $message, 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }

    public static function fail(string $code, string $message, int $status, mixed $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
