<?php

namespace App\SiteLibrary;

/** 十六进制颜色 → 颜色大类（素材筛选用） */
final class ColorFamily
{
    public const NAMES = [
        'red' => '红', 'orange' => '橙', 'yellow' => '黄', 'green' => '绿', 'cyan' => '青', 'blue' => '蓝', 'purple' => '紫', 'pink' => '粉',
        'black' => '黑', 'gray' => '灰', 'white' => '白',
    ];

    public static function of(string $hex): string
    {
        $h = ltrim($hex, '#');
        if (strlen($h) === 3) {
            $h = $h[0].$h[0].$h[1].$h[1].$h[2].$h[2];
        }
        [$r, $g, $b] = array_map(static fn (string $x): float => hexdec($x) / 255, str_split($h, 2));
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $l = ($max + $min) / 2;
        $d = $max - $min;
        if ($d < 0.06) {
            return $l < 0.2 ? 'black' : ($l > 0.88 ? 'white' : 'gray');
        }
        if ($l > 0.95) {
            return 'white';
        }
        if ($l < 0.05) {
            return 'black';
        }
        $hue = match ($max) {
            $r => fmod(($g - $b) / $d + 6, 6),
            $g => ($b - $r) / $d + 2,
            default => ($r - $g) / $d + 4,
        } * 60;

        return match (true) {
            $hue < 14, $hue >= 345 => 'red',
            $hue < 42 => 'orange',
            $hue < 68 => 'yellow',
            $hue < 165 => 'green',
            $hue < 195 => 'cyan',
            $hue < 255 => 'blue',
            $hue < 300 => 'purple',
            default => 'pink',
        };
    }

    /**
     * 清单里的颜色按主次排，取前两种的大类。
     *
     * @param  list<string>  $colors
     * @return list<string>
     */
    public static function tags(array $colors): array
    {
        return array_values(array_unique(array_map(self::of(...), array_slice($colors, 0, 2))));
    }
}
