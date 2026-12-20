<?php

namespace App\Jdy2;

/** jdy2 overlay（RT2-N4）：比较两格的值是不是同一个。页面打开再存回来，写法会有出入（空串和 null、数字和数字文本、成员对象多几个键）。 */
final class RowValue
{
    public static function blank(mixed $v): bool
    {
        return self::canonical($v) === '';
    }

    public static function same(mixed $a, mixed $b): bool
    {
        return $a === $b || self::canonical($a) === self::canonical($b);
    }

    public static function canonical(mixed $v): string
    {
        if ($v === null) {
            return '';
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if (is_int($v) || is_float($v)) {
            return self::number((string) $v);
        }
        if (is_string($v)) {
            $t = trim($v);
            if ($t !== '' && ($t[0] === '{' || $t[0] === '[')) {
                $j = json_decode($t, true);
                if (is_array($j)) {
                    return self::canonical($j);
                }
            }

            return self::number($t);
        }
        if (! is_array($v) || $v === []) {
            return '';
        }
        if (array_is_list($v)) {
            $parts = array_map(self::canonical(...), $v);

            return implode('', $parts) === '' ? '' : '['.json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE).']';
        }
        // 成员、部门、附件、关联记录：认编号，显示文字不算
        foreach (['mongoInstanceId', 'mongo_instance_id', 'id', 'uid'] as $k) {
            if (isset($v[$k]) && is_scalar($v[$k]) && trim((string) $v[$k]) !== '') {
                return '#'.trim((string) $v[$k]);
            }
        }
        $parts = array_filter(array_map(self::canonical(...), $v), static fn (string $x): bool => $x !== '');
        ksort($parts);

        return $parts === [] ? '' : '{'.json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE).'}';
    }

    /** 1、1.0、"1.00" 是一个数；位数太多的、带前导 0 的（编号）按文字比 */
    private static function number(string $t): string
    {
        if (preg_match('/^-?(0|[1-9]\d*)(\.\d+)?$/', $t) !== 1 || strlen(preg_replace('/\D/', '', $t) ?? '') > 15) {
            return $t;
        }
        $t = str_contains($t, '.') ? rtrim(rtrim($t, '0'), '.') : $t;

        return $t === '-0' ? '0' : $t;
    }
}
