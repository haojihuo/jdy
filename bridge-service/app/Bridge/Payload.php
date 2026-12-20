<?php

namespace App\Bridge;

/**
 * 宽容读报文：同一个字段可能是 camelCase 或 snake_case（契约文档未到手前按方案正文实现，两种都认）。
 */
final class Payload
{
    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $keys  按优先级给的候选键名
     */
    public static function get(array $data, array $keys, mixed $default = null): mixed
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $data) && $data[$key] !== null) {
                return $data[$key];
            }
        }

        return $default;
    }

    /** @param array<string, mixed> $data */
    public static function str(array $data, array $keys, string $default = ''): string
    {
        $v = self::get($data, $keys);
        if ($v === null || is_array($v)) {
            return $default;
        }

        return trim((string) $v);
    }

    /** @param array<string, mixed> $data */
    public static function strOrNull(array $data, array $keys): ?string
    {
        $v = self::str($data, $keys);

        return $v === '' ? null : $v;
    }

    /** @param array<string, mixed> $data */
    public static function int(array $data, array $keys, int $default = 0): int
    {
        $v = self::get($data, $keys);

        return is_numeric($v) ? (int) $v : $default;
    }

    /**
     * 列表字段：data.members / members / data.items …
     *
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    public static function list(array $data, array $keys): array
    {
        $v = self::get($data, $keys);
        if (! is_array($v)) {
            return [];
        }
        // 关联数组（单个对象）也当成一条
        if ($v !== [] && array_keys($v) !== range(0, count($v) - 1)) {
            return [$v];
        }

        return array_values(array_filter($v, 'is_array'));
    }
}
