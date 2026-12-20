<?php

namespace App\Domain\Requirements;

/**
 * 字段名 / 列名 / 表单名的宽松比较。用户说「部门」，表单里叫「所属部门」，附件里叫「部门名称」，说的是同一件事。
 */
final class Names
{
    public static function fold(string $value): string
    {
        $value = mb_strtolower(mb_convert_kana($value, 'as', 'UTF-8'));

        return (string) preg_replace('/[\s\p{P}\p{S}]+/u', '', $value);
    }

    /** 按字（不是按字节）去掉两头的字符。PHP 的 trim 拿中文标点当字符集会把汉字切坏 */
    public static function trim(string $value, string $chars): string
    {
        $set = '['.preg_quote($chars, '/').'\s]+';

        return (string) preg_replace('/^'.$set.'|'.$set.'$/u', '', $value);
    }

    /** 去掉不影响意思的尾巴：部门名称 → 部门，设备类型字段 → 设备类型 */
    public static function core(string $value): string
    {
        $folded = self::fold($value);
        $core = (string) preg_replace('/(字段|选项|名称|名字|名|一列|列|栏)$/u', '', $folded);

        return $core !== '' ? $core : $folded;
    }

    /**
     * 匹配程度：3 = 同名，2 = 去掉「名称」之类后同名，1 = 一个包含另一个（所属部门 / 部门），0 = 不相干。
     */
    public static function score(string $a, string $b): int
    {
        $fa = self::fold($a);
        $fb = self::fold($b);

        if ($fa === '' || $fb === '') {
            return 0;
        }
        if ($fa === $fb) {
            return 3;
        }

        $ca = self::core($a);
        $cb = self::core($b);

        if ($ca === $cb) {
            return 2;
        }

        // 一个字的词（「名」「号」）包含关系没有意义
        if (min(mb_strlen($ca), mb_strlen($cb)) < 2) {
            return 0;
        }

        // 中文修饰语在前、中心词在后：所属部门、设备状态。中心词相同才算；「部门主管」和「部门」不是一回事
        return str_ends_with($ca, $cb) || str_ends_with($cb, $ca) ? 1 : 0;
    }

    /**
     * 从一堆候选里挑最像的（可能并列）。
     *
     * @param  array<int|string, string>  $candidates  key => 名字
     * @return array{score: int, keys: list<int|string>}
     */
    public static function best(string $wanted, array $candidates): array
    {
        $score = 0;
        $keys = [];

        foreach ($candidates as $key => $name) {
            $s = self::score($wanted, $name);

            if ($s > $score) {
                [$score, $keys] = [$s, [$key]];
            } elseif ($s === $score && $s > 0) {
                $keys[] = $key;
            }
        }

        return ['score' => $score, 'keys' => $keys];
    }
}
