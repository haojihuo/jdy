<?php

namespace App\Support;

/**
 * 按字（不是按字节）去两头的字符。
 *
 * PHP 自带的 trim/rtrim/ltrim 把第二个参数当「字节集合」：给它「、」「。」「「」」这类中文标点，
 * 会把末字节相同的汉字切掉半个（「刀」E5 88 80 的 0x80 和「、」E3 80 81 撞上），
 * 拼进提示词就是坏 UTF-8，json_encode 直接失败（会话 63 / 复测 B1）。凡是字符集里有非 ASCII 的都用这里。
 */
final class Text
{
    public static function trim(string $value, string $chars): string
    {
        return self::cut($value, $chars, true, true);
    }

    public static function rtrim(string $value, string $chars): string
    {
        return self::cut($value, $chars, false, true);
    }

    public static function ltrim(string $value, string $chars): string
    {
        return self::cut($value, $chars, true, false);
    }

    /** 送给模型 / 写进 JSON 前兜底：坏字节换成「?」，不让一处脏字把整次调用拖垮 */
    public static function scrub(string $value): string
    {
        return mb_check_encoding($value, 'UTF-8') ? $value : mb_scrub($value, 'UTF-8');
    }

    private static function cut(string $value, string $chars, bool $left, bool $right): string
    {
        if ($value === '' || $chars === '') {
            return $value;
        }

        $value = self::scrub($value);
        $set = '['.preg_quote(self::scrub($chars), '/').']+';
        $pattern = $left && $right ? '/^'.$set.'|'.$set.'$/u' : ($left ? '/^'.$set.'/u' : '/'.$set.'$/u');
        $out = preg_replace($pattern, '', $value);

        return $out ?? $value;
    }
}
