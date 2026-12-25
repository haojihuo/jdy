<?php

namespace App\Jdy2Counter;

/** jdy2 overlay 新增文件：数量全程用文字 + bcmath，小数 6 位，不经过浮点数。 */
final class Dec
{
    public const SCALE = 6;

    public static function add(string $a, string $b): string
    {
        return bcadd($a, $b, self::SCALE);
    }

    public static function sub(string $a, string $b): string
    {
        return bcsub($a, $b, self::SCALE);
    }

    public static function cmp(string $a, string $b): int
    {
        return bccomp($a, $b, self::SCALE);
    }

    public static function neg(string $a): string
    {
        return bcsub('0', $a, self::SCALE);
    }

    public static function abs(string $a): string
    {
        return self::cmp($a, '0') < 0 ? self::neg($a) : self::add($a, '0');
    }

    public static function zero(string $a): bool
    {
        return self::cmp($a, '0') === 0;
    }

    /** 给人看：去掉末尾的 0 */
    public static function show(string $a): string
    {
        $a = self::add($a, '0');

        return rtrim(rtrim($a, '0'), '.') === '-0' ? '0' : rtrim(rtrim($a, '0'), '.');
    }

    /** 表单里的值转成数量；null = 不是一个写得明白的数（科学计数法、千分位、文字都不认） */
    public static function parse(mixed $v): ?string
    {
        if (is_float($v)) {
            // 浮点数按最短写法取（0.1 就是 0.1）；太大太小会变成科学计数法，不认
            $v = json_encode($v);
        }
        if (is_int($v)) {
            $v = (string) $v;
        }
        $v = is_string($v) ? trim($v) : '';
        if (preg_match('/^-?\d{1,18}(\.\d+)?$/', $v) !== 1) {
            return null;
        }

        return $v;
    }

    /** 有效小数位数 */
    public static function decimals(string $v): int
    {
        return str_contains($v, '.') ? strlen(rtrim(substr($v, strpos($v, '.') + 1), '0')) : 0;
    }
}
