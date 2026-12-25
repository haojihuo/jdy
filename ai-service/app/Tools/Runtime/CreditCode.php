<?php

namespace App\Tools\Runtime;

/** 统一社会信用代码的校验位（GB 32100-2015）：18 位，前 17 位加权求和，模 31 */
final class CreditCode
{
    private const CHARS = '0123456789ABCDEFGHJKLMNPQRTUWXY';

    private const WEIGHTS = [1, 3, 9, 27, 19, 26, 16, 17, 20, 29, 25, 13, 8, 24, 10, 30, 28];

    public static function valid(string $code): bool
    {
        if (strlen($code) !== 18) {
            return false;
        }
        $sum = 0;
        foreach (self::WEIGHTS as $i => $w) {
            $n = strpos(self::CHARS, $code[$i]);
            if ($n === false) {
                return false;
            }
            $sum += $n * $w;
        }

        return self::CHARS[(31 - $sum % 31) % 31] === $code[17];
    }

    /** @return array{level: string, text: string} 只提示，不改字 */
    public static function check(string $code): array
    {
        $code = strtoupper(trim($code));
        if (self::valid($code)) {
            return ['level' => 'ok', 'text' => '校验通过'];
        }
        if (preg_match('/^\d{15}$/', $code) === 1) {
            return ['level' => 'unknown', 'text' => '旧的注册号，请核对'];
        }

        return ['level' => 'review', 'text' => strlen($code) === 18 ? '信用代码校验不过，可能认错了字，请核对' : '信用代码应该是 18 位，请核对'];
    }
}
