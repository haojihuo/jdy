<?php

namespace App\Site\Render;

/** 按对比度给颜色配字（WCAG 相对亮度）。正文要 4.5:1 */
class Contrast
{
    /** @return array{0: string, 1: string} [压在这个颜色上的字, 这个颜色当文字放在 $bg 上时用的颜色] */
    public static function pair(string $color, string $bg): array
    {
        $c = self::rgb($color);
        $b = self::rgb($bg);
        $on = self::ratio($c, [255, 255, 255]) >= self::ratio($c, [17, 20, 24]) ? '#fff' : '#111418';
        // 不够清楚就往黑（浅色底）或往白（深色底）靠，直到够
        $to = self::ratio($b, [0, 0, 0]) > self::ratio($b, [255, 255, 255]) ? 0 : 255;
        $t = $c;
        for ($i = 1; $i <= 20 && self::ratio($t, $b) < 4.5; $i++) {
            $t = array_map(fn (int $v): int => (int) round($v + ($to - $v) * $i / 20), $c);
        }

        return [$on, vsprintf('#%02x%02x%02x', $t)];
    }

    /** @return list<int> */
    private static function rgb(string $hex): array
    {
        $h = ltrim($hex, '#');
        $h = strlen($h) < 6 ? preg_replace('/(.)/', '$1$1', substr($h, 0, 3)) : substr($h, 0, 6);

        return preg_match('/^[0-9a-f]{6}$/i', (string) $h) === 1 ? array_map('hexdec', str_split((string) $h, 2)) : [255, 255, 255];
    }

    /** @param list<int> $a @param list<int> $b */
    public static function ratio(array $a, array $b): float
    {
        $l = static function (array $c): float {
            $v = array_map(static fn (int $x): float => ($x /= 255) <= 0.03928 ? $x / 12.92 : (($x + 0.055) / 1.055) ** 2.4, $c);

            return 0.2126 * $v[0] + 0.7152 * $v[1] + 0.0722 * $v[2];
        };
        [$x, $y] = [$l($a), $l($b)];

        return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
    }
}
