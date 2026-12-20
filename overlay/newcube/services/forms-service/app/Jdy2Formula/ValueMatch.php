<?php

namespace App\Jdy2Formula;

/** 提交的值和算出来的值算不算同一个。宁可放过写法上的差别，不误拦 */
final class ValueMatch
{
    /** 存库的样子：空文本、空列表都算没有；数字字段里的数字文本转成数字 */
    public static function stored(FieldNode $n, mixed $v): mixed
    {
        if (Js::nil($v) || $v === '' || $v === [] || (is_float($v) && ! is_finite($v))) {
            return null;
        }
        if ($n->type === 'number' && is_string($v)) {
            $t = Js::trim($v);
            if ($t === '') {
                return null;
            }
            $v = preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/D', $t) === 1 ? (float) $t : $v;
        }
        if (is_float($v)) {
            $v += 0.0;

            return floor($v) === $v && abs($v) < 9.0e15 ? (int) $v : $v;
        }

        return $v;
    }

    public static function same(FieldNode $n, mixed $a, mixed $b): bool
    {
        $a = self::stored($n, $a);
        $b = self::stored($n, $b);
        if ($a === $b) {
            return true;
        }
        if ($a === null || $b === null) {
            return false;
        }
        if (is_array($a) || is_array($b)) {
            return Js::str(is_array($a) ? $a : [$a]) === Js::str(is_array($b) ? $b : [$b]);
        }
        $x = self::plainNumber($a);
        $y = self::plainNumber($b);
        if ($x !== null && $y !== null) {
            return self::near($x, $y);
        }
        $s = self::text($a);
        $t = self::text($b);
        if ($n->type === 'date_time' && strlen($s) >= 7 && strlen($t) >= 7) {
            return str_starts_with($s, $t) || str_starts_with($t, $s); // 日期控件可能按显示格式截短
        }

        return $s === $t;
    }

    /** 15 位有效数字以内的差别不算差别 */
    public static function near(float $a, float $b): bool
    {
        return abs($a - $b) <= max(1e-9, 1e-12 * max(abs($a), abs($b)));
    }

    private static function plainNumber(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }

        return is_string($v) && preg_match('/^[+-]?(?:\d{1,15}(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d{1,3})?$/D', Js::trim($v)) === 1 ? (float) Js::trim($v) : null;
    }

    /** 文字里的「12.50」和「12.5」看成一样：录入框里是文本，存下来是数字 */
    private static function text(mixed $v): string
    {
        $s = Js::trim(Js::str($v));

        return preg_replace(['/(\.\d*?)0+(?!\d)/', '/\.(?!\d)/'], ['$1', ''], $s) ?? $s;
    }
}
