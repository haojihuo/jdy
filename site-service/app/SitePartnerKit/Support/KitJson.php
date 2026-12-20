<?php

namespace App\SitePartnerKit\Support;

use Illuminate\Http\JsonResponse;

/** 统一回包 {code, message, data}（同 S1-接口 §1.3） */
final class KitJson
{
    public static function ok(mixed $data = null, string $message = ''): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => $message, 'data' => $data], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function fail(string $code, string $message, int $status, mixed $data = null): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
