<?php

namespace App\Support\Jdy2;

/**
 * Y3 只读代查看：响应脱敏（纵深防御；白名单本来就不含密钥类接口）。
 *   - 键名像口令 / 密钥 / 令牌 / 签名 / 连接串的值一律换成 [REDACTED]（包括布尔、数字）；
 *   - 键名像证件号 / 银行卡的值只留首尾；
 *   - 所有字符串里的 11 位手机号打成 138****5678（成员列表、表单数据里的手机号都不给平台员工看明文）。
 */
final class Jdy2SupportViewScrubber
{
    private const SECRET_KEY = '/(passw|pwd|secret|token|api[_-]?key|apikey|access[_-]?key|private[_-]?key|app[_-]?secret|credential|signature|sign[_-]?key|aes[_-]?key|encoding[_-]?aes|cookie|session[_-]?key|dsn|conn(ection)?[_-]?str|jdbc|authorization|mch[_-]?key|cert[_-]?pem|key[_-]?pem)/i';

    private const ID_KEY = '/(id[_-]?card|idcard|id[_-]?number|identity[_-]?no|bank[_-]?card|bank[_-]?account|card[_-]?no|passport)/i';

    public static function scrub(mixed $data, int $depth = 0): mixed
    {
        if ($depth > 48) {
            return '[TRUNCATED]';
        }
        if (is_string($data)) {
            return self::maskPhones($data);
        }
        if (! is_array($data)) {
            return $data;
        }
        foreach ($data as $k => $v) {
            if (is_string($k) && preg_match(self::SECRET_KEY, $k) === 1) {
                $data[$k] = $v === null || $v === '' ? $v : '[REDACTED]';

                continue;
            }
            if (is_string($k) && (is_string($v) || is_int($v)) && preg_match(self::ID_KEY, $k) === 1) {
                $data[$k] = self::maskMiddle((string) $v);

                continue;
            }
            $data[$k] = self::scrub($v, $depth + 1);
        }

        return $data;
    }

    public static function maskPhones(string $s): string
    {
        if (! preg_match('/1[3-9]\d{9}/', $s)) {
            return $s;
        }

        return (string) preg_replace('/(?<!\d)(\+?86[- ]?)?(1[3-9]\d)\d{4}(\d{4})(?!\d)/', '$1$2****$3', $s);
    }

    private static function maskMiddle(string $v): string
    {
        $len = mb_strlen($v);
        if ($len <= 4) {
            return str_repeat('*', $len);
        }

        return mb_substr($v, 0, 2).str_repeat('*', $len - 4).mb_substr($v, -2);
    }
}
