<?php

namespace App\Survey;

use App\Models\Survey;

/**
 * 短链码：6 位，去掉易混字符（0 O o 1 l I），55^6 ≈ 277 亿；撞了就重摇。
 */
final class CodeGenerator
{
    private const ALPHABET = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function generate(?int $length = null): string
    {
        $length ??= (int) config('survey.code_length', 6);
        for ($attempt = 0; $attempt < 20; $attempt++) {
            $code = self::random($length);
            if (! Survey::withTrashed()->where('code', $code)->exists()) {
                return $code;
            }
        }
        // 20 次都撞上几乎不可能；兜底加一位
        return self::random($length + 1);
    }

    public static function random(int $length): string
    {
        $alphabet = self::ALPHABET;
        $max = strlen($alphabet) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= $alphabet[random_int(0, $max)];
        }

        return $out;
    }

    public static function isValid(string $code): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9]{4,12}$/', $code);
    }
}
