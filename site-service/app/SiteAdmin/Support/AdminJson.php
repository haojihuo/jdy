<?php

namespace App\SiteAdmin\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * S5 的回包与小工具（统一 {code, message, data}，S1-接口 §1.3；错误抛 App\Site\Support\SiteException，由 S1 的 bootstrap 渲染）。
 */
final class AdminJson
{
    public static function ok(mixed $data = null, int $status = 200): JsonResponse
    {
        return response()->json(['code' => 'OK', 'message' => 'ok', 'data' => $data], $status, [], JSON_UNESCAPED_UNICODE);
    }

    /** 网关 X-User-Name 是 rawurlencode 过的（Y1 §8）：解码、去控制字符、截 64 字 */
    public static function userName(Request $request): ?string
    {
        $raw = (string) $request->headers->get('X-User-Name', '');
        if ($raw === '') {
            return null;
        }
        $name = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', rawurldecode($raw)));

        return $name === '' ? null : mb_substr($name, 0, 64);
    }

    /** 时间统一 ISO 8601（null 原样） */
    public static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return \Carbon\CarbonImmutable::parse((string) $v)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /** 原因 / 备注：去控制字符、首尾空白 */
    public static function text(mixed $v, int $max = 500): string
    {
        $s = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', is_scalar($v) ? (string) $v : ''));

        return mb_substr($s, 0, $max);
    }
}
