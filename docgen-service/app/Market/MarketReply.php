<?php

namespace App\Market;

use Illuminate\Http\JsonResponse;

/** 市场口统一返回 {code, message, data}（契约 product/15 §2），和 docgen 浏览器接口的老格式分开。 */
final class MarketReply
{
    /** @param  array<string, mixed>  $data */
    public static function ok(array $data, int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => '', 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }

    /** @param  array<string, mixed>  $data */
    public static function fail(string $code, string $message, int $status, array $data = []): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => (object) $data], $status, [], JSON_UNESCAPED_UNICODE);
    }
}
