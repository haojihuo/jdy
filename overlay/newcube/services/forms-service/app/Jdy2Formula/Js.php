<?php

namespace App\Jdy2Formula;

/**
 * 电脑端公式程序用到的 JavaScript 取值规则：数字转文本、文本转数字、去空格、四舍五入、定小数位。
 * 只给本目录的公式程序用；所有数字都按双精度浮点处理，和浏览器一致。
 */
final class Js
{
    /** JavaScript 的空白字符 */
    public const WS = '\x{09}-\x{0D}\x{20}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

    public static function nil(mixed $v): bool
    {
        return $v === null || $v === Undef::It;
    }

    public static function isNum(mixed $v): bool
    {
        return is_int($v) || is_float($v);
    }

    public static function trim(string $s): string
    {
        $n = strlen($s);
        if ($n === 0) {
            return $s;
        }
        $a = ord($s[0]);
        $b = ord($s[$n - 1]);
        if ($a > 32 && $a < 128 && $b > 32 && $b < 128) {
            return $s;
        }

        return preg_replace('/^['.self::WS.']+|['.self::WS.']+$/uD', '', $s) ?? $s;
    }

    /** String(v) */
    public static function str(mixed $v): string
    {
        if (is_string($v)) {
            return $v;
        }
        if (is_int($v)) {
            return abs($v) < 9007199254740992 ? (string) $v : self::numStr((float) $v);
        }
        if (is_float($v)) {
            return self::numStr($v);
        }
        if (is_bool($v)) {
            return $v ? 'true' : 'false';
        }
        if ($v === null) {
            return 'null';
        }
        if ($v === Undef::It) {
            return 'undefined';
        }
        if (is_array($v)) {
            if (! array_is_list($v)) {
                return '[object Object]';
            }

            return implode(',', array_map(static fn (mixed $x): string => self::nil($x) ? '' : self::str($x), $v));
        }

        return '[object Object]';
    }

    /** Number 转文本 */
    public static function numStr(float $v): string
    {
        if (is_nan($v)) {
            return 'NaN';
        }
        if (is_infinite($v)) {
            return $v > 0 ? 'Infinity' : '-Infinity';
        }
        if ($v === 0.0) {
            return '0';
        }
        [$neg, $digits, $point] = self::shortest($v);
        $k = strlen($digits);
        if ($point > 21 || $point < -5) {
            $e = $point - 1;
            $s = $digits[0].($k > 1 ? '.'.substr($digits, 1) : '').'e'.($e < 0 ? '-' : '+').abs($e);
        } elseif ($point >= $k) {
            $s = $digits.str_repeat('0', $point - $k);
        } elseif ($point > 0) {
            $s = substr($digits, 0, $point).'.'.substr($digits, $point);
        } else {
            $s = '0.'.str_repeat('0', -$point).$digits;
        }

        return ($neg ? '-' : '').$s;
    }

    /**
     * 能还原出同一个浮点数的最短十进制写法。
     *
     * @return array{0: bool, 1: string, 2: int} 是否负数、有效数字、小数点在第几位之后
     */
    public static function shortest(float $v): array
    {
        $text = ini_get('serialize_precision') === '-1' ? var_export($v, true) : '';
        if ($text === '' || (float) $text !== $v) {
            for ($p = 0; $p <= 16; $p++) {
                $text = sprintf('%.'.$p.'e', $v);
                if ((float) $text === $v) {
                    break;
                }
            }
        }
        $neg = $text[0] === '-';
        $text = strtolower(ltrim($text, '-'));
        [$m, $e] = array_pad(explode('e', $text, 2), 2, '0');
        [$i, $f] = array_pad(explode('.', $m, 2), 2, '');
        $point = strlen($i) + (int) $e;
        $digits = $i.$f;
        $lead = strspn($digits, '0');
        $digits = rtrim(substr($digits, $lead), '0');

        return [$neg, $digits === '' ? '0' : $digits, $point - $lead];
    }

    /** Number(文本) */
    public static function numOf(mixed $v): float
    {
        if (self::isNum($v)) {
            return (float) $v;
        }
        if (is_bool($v)) {
            return $v ? 1.0 : 0.0;
        }
        if ($v === null) {
            return 0.0;
        }
        if ($v === Undef::It) {
            return NAN;
        }
        $s = self::trim(self::str($v));
        if ($s === '') {
            return 0.0;
        }
        if (preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/D', $s) === 1) {
            return (float) $s;
        }
        if (preg_match('/^([+-]?)Infinity$/D', $s, $m) === 1) {
            return $m[1] === '-' ? -INF : INF;
        }
        if (preg_match('/^0(?:x[0-9a-f]+|o[0-7]+|b[01]+)$/Di', $s) === 1) {
            $base = ['x' => 16, 'o' => 8, 'b' => 2][strtolower($s[1])];
            $n = 0.0;
            foreach (str_split(substr($s, 2)) as $c) {
                $n = $n * $base + hexdec($c);
            }

            return $n;
        }

        return NAN;
    }

    /** Math.round：正好一半时往大的方向进 */
    public static function round(float $x): float
    {
        if (! is_finite($x)) {
            return $x;
        }
        $f = floor($x);

        return $x - $f >= 0.5 ? $f + 1 : $f;
    }

    /** Number.prototype.toFixed：按浮点数的真实值取舍，正好一半时往绝对值大的方向进 */
    public static function toFixed(float $x, int $n): string
    {
        if (is_nan($x)) {
            return 'NaN';
        }
        if (abs($x) >= 1e21) {
            return self::numStr($x);
        }
        $long = sprintf('%.'.($n + 30).'F', abs($x));
        $cut = strlen($long) - 30;
        $tail = substr($long, $cut);
        $head = rtrim(substr($long, 0, $cut), '.');
        if ($tail[0] >= '5') {
            $head = self::increment($head);
        }

        return ($x < 0 ? '-' : '').$head;
    }

    /** 十进制文本最后一位加 1（可以带小数点） */
    public static function increment(string $digits): string
    {
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            if ($digits[$i] === '.') {
                continue;
            }
            if ($digits[$i] !== '9') {
                $digits[$i] = (string) ((int) $digits[$i] + 1);

                return $digits;
            }
            $digits[$i] = '0';
        }

        return '1'.$digits;
    }

    /** JSON.stringify（文本和文本列表） */
    public static function json(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    public static function len16(string $s): int
    {
        return intdiv(strlen((string) mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** s.slice(start, end)，按 UTF-16 的位置数 */
    public static function slice16(string $s, float $start, ?float $end = null): string
    {
        $u = (string) mb_convert_encoding($s, 'UTF-16LE', 'UTF-8');
        $n = intdiv(strlen($u), 2);
        $a = (int) min($n, max(0, $start));
        $b = $end === null ? $n : (int) min($n, max(0, $end));
        if ($b <= $a) {
            return '';
        }

        return (string) mb_convert_encoding(substr($u, $a * 2, ($b - $a) * 2), 'UTF-8', 'UTF-16LE');
    }

    /** within.indexOf(find, from)，找不到返回 -1，按 UTF-16 的位置数 */
    public static function indexOf16(string $within, string $find, float $from): int
    {
        $w = (string) mb_convert_encoding($within, 'UTF-16LE', 'UTF-8');
        $f = (string) mb_convert_encoding($find, 'UTF-16LE', 'UTF-8');
        $n = intdiv(strlen($w), 2);
        $at = (int) min($n, max(0, $from));
        if ($f === '') {
            return $at;
        }
        $pos = $at * 2;
        while (($pos = strpos($w, $f, $pos)) !== false) {
            if ($pos % 2 === 0) {
                return intdiv($pos, 2);
            }
            $pos++;
        }

        return -1;
    }

    /** 浏览器里英文、数字、符号的先后（符号在数字前，数字在字母前，同一个字母小写在前） */
    private const ORDER = "\t\n\v\f\r _-,;:!?.'\"()[]{}@*/\\&#%`^+<=>|~$0123456789";

    private const HAN = 9000;

    /** a.localeCompare(b)。只有两边不同的地方都是英文、数字、符号时才有把握 */
    public static function compareText(string $a, string $b): int
    {
        if ($a === $b) {
            return 0;
        }
        $x = mb_str_split($a, 1, 'UTF-8');
        $y = mb_str_split($b, 1, 'UTF-8');
        $case = 0;
        $n = min(count($x), count($y));
        for ($i = 0; $i < $n; $i++) {
            if ($x[$i] === $y[$i]) {
                continue;
            }
            $p = self::weight($x[$i]);
            $q = self::weight($y[$i]);
            if (max($p[0], $q[0]) === self::HAN && min($p[0], $q[0]) >= 1000) {
                throw new CannotCompute(CannotCompute::TEXT_ORDER); // 汉字之间、汉字和字母的先后，随浏览器语言变
            }
            if ($p[0] !== $q[0]) {
                return $p[0] <=> $q[0];
            }
            $case = $case !== 0 ? $case : $p[1] <=> $q[1];
        }
        if (count($x) !== count($y)) {
            $rest = count($x) > count($y) ? $x[$n] : $y[$n];
            if (strlen($rest) === 1 && ord($rest) < 32 && ! str_contains(self::ORDER, $rest)) {
                throw new CannotCompute(CannotCompute::TEXT_ORDER);
            }

            return count($x) <=> count($y);
        }

        return $case;
    }

    /** @return array{0: int, 1: int} */
    private static function weight(string $c): array
    {
        if (strlen($c) === 1) {
            $o = ord($c);
            if (($o >= 65 && $o <= 90) || ($o >= 97 && $o <= 122)) {
                return [1000 + ($o | 32), $o < 97 ? 1 : 0];
            }
            $at = strpos(self::ORDER, $c);
            if ($at !== false) {
                return [$at, 0];
            }
        }
        if (preg_match('/^[\x{4E00}-\x{9FFF}]$/u', $c) === 1) {
            return [self::HAN, 0]; // 汉字一定排在数字、符号后面
        }
        throw new CannotCompute(CannotCompute::TEXT_ORDER);
    }
}
