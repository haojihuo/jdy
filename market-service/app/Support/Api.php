<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

/** 统一返回 {code, message, data}（契约 §2） */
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

    /** 分页结果统一形状 {items, total, page, per_page} */
    public static function page(\Illuminate\Database\Query\Builder $q, \Illuminate\Http\Request $r, ?callable $map = null, int $max = 100): array
    {
        $per = max(1, min($max, (int) $r->query('per_page', 20)));
        $page = max(1, (int) $r->query('page', 1));
        $total = (clone $q)->count();
        $rows = $q->forPage($page, $per)->get();
        $items = $map ? $rows->map($map)->values()->all() : $rows->all();

        return ['items' => $items, 'total' => $total, 'page' => $page, 'per_page' => $per];
    }
}
