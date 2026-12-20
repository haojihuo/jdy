<?php

namespace App\TwoFactor;

/**
 * RFC 6238 TOTP（SHA1 / 6 位 / 30 秒）+ RFC 4648 base32。纯函数，不依赖框架。
 */
final class Totp
{
    public const PERIOD = 30;

    public const DIGITS = 6;

    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    public static function step(?int $time = null): int
    {
        return intdiv($time ?? time(), self::PERIOD);
    }

    public static function code(string $secretB32, int $step): string
    {
        $key = self::base32Decode($secretB32);
        $msg = pack('N2', ($step >> 32) & 0xFFFFFFFF, $step & 0xFFFFFFFF);
        $h = hash_hmac('sha1', $msg, $key, true);
        $o = ord($h[19]) & 0x0F;
        $bin = ((ord($h[$o]) & 0x7F) << 24) | ((ord($h[$o + 1]) & 0xFF) << 16) | ((ord($h[$o + 2]) & 0xFF) << 8) | (ord($h[$o + 3]) & 0xFF);

        return str_pad((string) ($bin % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * 校验；返回命中的步数（用于防重放：同一步不能用两次），没命中返回 null。
     * $notAfterStep：上次成功的步数，<= 它的一律不认。
     */
    public static function match(string $secretB32, string $code, int $window = 1, ?int $time = null, ?int $lastStep = null): ?int
    {
        if (preg_match('/^\d{6}$/', $code) !== 1 || $secretB32 === '') {
            return null;
        }
        $now = self::step($time);
        for ($d = -$window; $d <= $window; $d++) {
            $s = $now + $d;
            if ($lastStep !== null && $s <= $lastStep) {
                continue;
            }
            if (hash_equals(self::code($secretB32, $s), $code)) {
                return $s;
            }
        }

        return null;
    }

    public static function uri(string $secretB32, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer).':'.rawurlencode($account);

        return 'otpauth://totp/'.$label.'?secret='.$secretB32.'&issuer='.rawurlencode($issuer).'&algorithm=SHA1&digits=6&period=30';
    }

    public static function base32Encode(string $bin): string
    {
        $bits = '';
        foreach (str_split($bin) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $b32): string
    {
        $b32 = strtoupper((string) preg_replace('/[\s=]+/', '', $b32));
        $bits = '';
        foreach (str_split($b32) as $c) {
            $i = strpos(self::ALPHABET, $c);
            if ($i === false) {
                return '';
            }
            $bits .= str_pad(decbin($i), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }

        return $out;
    }
}
