<?php

namespace App\Bridge;

final class Phone
{
    /** 只留数字；去掉 +86 / 86 前缀；非 11 位大陆手机号返回 null */
    public static function normalize(mixed $raw): ?string
    {
        if (! is_string($raw) && ! is_int($raw)) {
            return null;
        }
        $digits = preg_replace('/\D+/', '', (string) $raw) ?? '';
        if (strlen($digits) === 13 && str_starts_with($digits, '86')) {
            $digits = substr($digits, 2);
        }

        return preg_match('/^1[3-9]\d{9}$/', $digits) === 1 ? $digits : null;
    }

    /** 日志 / 对外错误里只出现脱敏手机号：138****1234 */
    public static function mask(?string $phone): string
    {
        if ($phone === null || $phone === '') {
            return '';
        }
        $len = strlen($phone);
        if ($len <= 7) {
            return str_repeat('*', $len);
        }

        return substr($phone, 0, 3).str_repeat('*', $len - 7).substr($phone, -4);
    }
}
