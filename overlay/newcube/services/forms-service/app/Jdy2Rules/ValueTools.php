<?php

namespace App\Jdy2Rules;

/**
 * jdy2 overlay（第四波 Z2）：规则引擎用的取值、规范化、条件判断小工具。全是纯函数，方便单测。
 */
final class ValueTools
{
    public const OPS = ['eq', 'ne', 'in', 'not_in', 'empty', 'not_empty', 'gt', 'lt'];

    /** 比较用的文本规范化：去首尾空白、全角转半角、英文转小写 */
    public static function normalizeText(string $s): string
    {
        $s = self::toHalfWidth($s);
        $s = preg_replace('/^[\s\x{3000}\x{00A0}]+|[\s\x{3000}\x{00A0}]+$/u', '', $s) ?? trim($s);

        return strtolower($s);
    }

    /** 全角 ASCII（U+FF01–U+FF5E）与全角空格（U+3000）转成半角 */
    public static function toHalfWidth(string $s): string
    {
        if ($s === '' || ! preg_match('/[\x{3000}\x{FF01}-\x{FF5E}]/u', $s)) {
            return $s;
        }

        return preg_replace_callback('/[\x{3000}\x{FF01}-\x{FF5E}]/u', static function (array $m): string {
            $cp = mb_ord($m[0], 'UTF-8');

            return $cp === 0x3000 ? ' ' : mb_chr($cp - 0xFEE0, 'UTF-8');
        }, $s) ?? $s;
    }

    public static function isEmpty(mixed $v): bool
    {
        if ($v === null) {
            return true;
        }
        if (is_string($v)) {
            return self::normalizeText($v) === '';
        }
        if (is_array($v)) {
            if ($v === []) {
                return true;
            }
            if (array_is_list($v)) {
                foreach ($v as $item) {
                    if (! self::isEmpty($item)) {
                        return false;
                    }
                }

                return true;
            }
            // 对象形态（成员 / 部门 / 选择数据）：认 id 类键
            $s = self::scalar($v);

            return $s === null || $s === '';
        }

        return false;
    }

    /** 单个值转成可比较的字符串；对象取 id / value / mongoInstanceId；数组（多值）返回 null */
    public static function scalar(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (is_bool($v)) {
            return $v ? '1' : '0';
        }
        if (is_int($v)) {
            return (string) $v;
        }
        if (is_float($v)) {
            return self::numberString($v);
        }
        if (is_string($v)) {
            return self::normalizeText($v);
        }
        if (is_array($v)) {
            if (array_is_list($v)) {
                return count($v) === 1 ? self::scalar($v[0]) : null;
            }
            foreach (['mongoInstanceId', 'mongo_instance_id', 'id', 'value', 'userId', 'user_id'] as $k) {
                if (array_key_exists($k, $v) && (is_scalar($v[$k]))) {
                    return self::normalizeText((string) $v[$k]);
                }
            }
        }

        return null;
    }

    /** 值展开成字符串列表（复选、多选成员都按多个值处理） */
    public static function values(mixed $v): array
    {
        if ($v === null) {
            return [];
        }
        if (is_array($v) && array_is_list($v)) {
            $out = [];
            foreach ($v as $item) {
                $s = self::scalar($item);
                if ($s !== null && $s !== '') {
                    $out[] = $s;
                }
            }

            return $out;
        }
        $s = self::scalar($v);

        return $s === null || $s === '' ? [] : [$s];
    }

    public static function numberString(float $f): string
    {
        if (is_finite($f) && floor($f) === $f && abs($f) < 1e15) {
            return (string) (int) $f;
        }

        return rtrim(rtrim(sprintf('%.10F', $f), '0'), '.');
    }

    public static function toNumber(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (is_string($v)) {
            $s = str_replace([',', '，', ' '], '', self::toHalfWidth(trim($v)));
            $pct = str_ends_with($s, '%');
            if ($pct) {
                $s = substr($s, 0, -1);
            }
            if ($s !== '' && is_numeric($s)) {
                return $pct ? (float) $s / 100 : (float) $s;
            }
        }
        if (is_array($v) && array_is_list($v) && count($v) === 1) {
            return self::toNumber($v[0]);
        }

        return null;
    }

    /** 日期 / 日期时间转成时间戳（业务时区）；认 Y-m-d、Y/m/d、Y-m-d H:i[:s]、ISO8601；时间戳数字（秒/毫秒）也认 */
    public static function toTimestamp(mixed $v): ?int
    {
        if (is_int($v) || is_float($v)) {
            $n = (int) $v;

            return $n > 100000000000 ? intdiv($n, 1000) : $n;
        }
        if (is_array($v) && array_is_list($v) && count($v) >= 1) {
            return self::toTimestamp($v[0]);
        }
        if (! is_string($v)) {
            return null;
        }
        $s = trim(self::toHalfWidth($v));
        if ($s === '' || ! preg_match('/^\d{4}[-\/.年]\d{1,2}([-\/.月]\d{1,2}日?)?([ T]\d{1,2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:?\d{2})?)?$/u', $s)) {
            return null;
        }
        $s = str_replace(['年', '月', '/', '.'], '-', $s);
        $s = str_replace('日', '', $s);
        if (preg_match('/^\d{4}-\d{1,2}$/', $s)) {
            $s .= '-01';
        }
        try {
            $tz = new \DateTimeZone((string) (function_exists('config') ? config('jdy2_audit.business_timezone', 'Asia/Shanghai') : 'Asia/Shanghai'));
            $dt = new \DateTimeImmutable($s, $tz);

            return $dt->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 比较两个值：数字优先，其次日期，最后按规范化文本。返回 -1/0/1；无法比较返回 null。
     */
    public static function compare(mixed $a, mixed $b): ?int
    {
        $na = self::toNumber($a);
        $nb = self::toNumber($b);
        if ($na !== null && $nb !== null) {
            return $na <=> $nb;
        }
        $ta = self::toTimestamp($a);
        $tb = self::toTimestamp($b);
        if ($ta !== null && $tb !== null) {
            return $ta <=> $tb;
        }
        $sa = self::scalar($a);
        $sb = self::scalar($b);
        if ($sa === null || $sb === null) {
            return null;
        }

        return strcmp($sa, $sb) <=> 0;
    }

    /**
     * 条件判断。$value 是记录里的值，$expected 是规则里配置的值（in / not_in 为数组）。
     * 多值字段（复选 / 多选）：eq = 含有该值；in = 与列表有交集。
     */
    public static function test(mixed $value, string $op, mixed $expected): bool
    {
        switch ($op) {
            case 'empty':
                return self::isEmpty($value);
            case 'not_empty':
                return ! self::isEmpty($value);
            case 'eq':
            case 'ne':
                $hit = self::matchesAny($value, [$expected]);

                return $op === 'eq' ? $hit : ! $hit;
            case 'in':
            case 'not_in':
                $list = is_array($expected) ? array_values($expected) : [$expected];
                $hit = self::matchesAny($value, $list);

                return $op === 'in' ? $hit : ! $hit;
            case 'gt':
            case 'lt':
                if (self::isEmpty($value)) {
                    return false;
                }
                $c = self::compare($value, $expected);
                if ($c === null) {
                    return false;
                }

                return $op === 'gt' ? $c > 0 : $c < 0;
        }

        return false;
    }

    private static function matchesAny(mixed $value, array $expectedList): bool
    {
        $have = self::values($value);
        if ($have === []) {
            // 记录里是空：只有期望值本身也是空才算相等
            foreach ($expectedList as $e) {
                if (self::isEmpty($e)) {
                    return true;
                }
            }

            return false;
        }
        foreach ($expectedList as $e) {
            if (self::isEmpty($e)) {
                continue;
            }
            $en = self::toNumber($e);
            foreach ($have as $h) {
                if ($h === self::scalar($e)) {
                    return true;
                }
                if ($en !== null && ($hn = self::toNumber($h)) !== null && abs($hn - $en) < 1e-9) {
                    return true;
                }
            }
        }

        return false;
    }

    /** 两个值在「是否改动」意义上是否相同（锁定字段用） */
    public static function same(mixed $a, mixed $b): bool
    {
        if (self::isEmpty($a) && self::isEmpty($b)) {
            return true;
        }
        $na = self::toNumber($a);
        $nb = self::toNumber($b);
        if ($na !== null && $nb !== null && ! is_array($a) && ! is_array($b)) {
            return abs($na - $nb) < 1e-9;
        }

        return self::canonical($a) === self::canonical($b);
    }

    private static function canonical(mixed $v): string
    {
        if (is_array($v)) {
            if (array_is_list($v)) {
                return '['.implode(',', array_map(self::canonical(...), $v)).']';
            }
            $s = self::scalar($v);
            if ($s !== null) {
                return $s;
            }
            ksort($v);

            return '{'.implode(',', array_map(static fn ($k, $x) => $k.':'.self::canonical($x), array_keys($v), $v)).'}';
        }
        if (is_string($v)) {
            return trim($v);
        }

        return json_encode($v) ?: '';
    }
}
