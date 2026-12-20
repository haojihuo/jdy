<?php

namespace App\Domain\CubeBuild\Plan;

/** 名称和说明文字的统一处理 */
final class Text
{
    /** 设计器保存时的上限 */
    public const TITLE_MAX = 50;

    /** 去掉换行、连续空白和会弄坏公式的方括号 */
    public static function clean(mixed $value): string
    {
        $text = is_scalar($value) ? (string) $value : '';
        $text = (string) preg_replace('/[\p{C}\s]+/u', ' ', $text);

        return trim(strtr($text, ['[' => '（', ']' => '）']));
    }

    public static function cut(string $text, int $max): string
    {
        return mb_strlen($text) <= $max ? $text : mb_substr($text, 0, $max - 1).'…';
    }

    /** 说明里用的短名字：太长会把进度条撑开 */
    public static function short(string $text, int $max = 12): string
    {
        return '「'.self::cut($text, $max).'」';
    }

    /** @param list<string> $items */
    public static function listing(array $items, int $show = 3): string
    {
        $head = implode('、', array_map(static fn (string $i): string => self::cut($i, 8), array_slice($items, 0, $show)));

        return count($items) > $show ? $head.' 等 '.count($items).' 个' : $head;
    }

    /**
     * 在 $taken 里不重名的名字，重了就加（2）（3），总长不超过 $max。
     *
     * @param  array<string, true>  $taken
     */
    public static function unique(string $name, array $taken, int $max = self::TITLE_MAX): string
    {
        $name = self::cut($name, $max);

        for ($i = 2, $try = $name; isset($taken[$try]); $i++) {
            $suffix = '（'.$i.'）';
            $try = self::cut($name, $max - mb_strlen($suffix)).$suffix;
        }

        return $try;
    }
}
