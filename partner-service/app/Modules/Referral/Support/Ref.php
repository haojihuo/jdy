<?php

namespace App\Modules\Referral\Support;

/** 推广模块的小工具：开关、哈希、格式校验。 */
final class Ref
{
    /** base32 去掉 0 / O / 1 / I：24 个字母 + 8 个数字 = 32 个字符 */
    public const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const CODE_LEN = 8;

    public static function enabled(): bool
    {
        return (bool) config('referral.enabled', false);
    }

    /** 统一规范化邀请码；格式不对返回 null（大小写不敏感，扫码软件有时会转小写） */
    public static function normCode(?string $code): ?string
    {
        $c = strtoupper(trim((string) $code));

        return preg_match('/^['.self::ALPHABET.']{'.self::CODE_LEN.'}$/', $c) ? $c : null;
    }

    /** 素材短号 s：只按字符串记录（PV 生成 6 位 [a-z0-9]），这里只挡格式不对的 */
    public static function normS(?string $s): ?string
    {
        $s = strtolower(trim((string) $s));

        return $s !== '' && preg_match('/^[a-z0-9]{1,16}$/', $s) ? $s : null;
    }

    /** 票据原文：base64url(32 随机字节) = 43 个字符 */
    public static function newToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function tokenValid(?string $raw): bool
    {
        return is_string($raw) && preg_match('/^[A-Za-z0-9_-]{43}$/', $raw) === 1;
    }

    public static function tokenHash(string $raw): string
    {
        return hash('sha256', $raw);
    }

    private static function salt(): string
    {
        $s = (string) config('partner.signal_salt', '');

        return $s !== '' ? $s : (string) config('app.key', '');
    }

    /** IP / UA 只存加盐哈希（异常看板按哈希归组，不落原文） */
    public static function hashOf(?string $v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : hash_hmac('sha256', $v, 'referral|'.self::salt());
    }

    public static function uaKind(?string $ua): string
    {
        $ua = (string) $ua;

        return match (true) {
            $ua === '' => 'other',
            (bool) preg_match('/bot|spider|crawl|curl|wget|python|java\//i', $ua) => 'bot',
            (bool) preg_match('/MicroMessenger/i', $ua) => 'wechat',
            (bool) preg_match('/Mobile|Android|iPhone|iPad|HarmonyOS/i', $ua) => 'mobile',
            default => 'pc',
        };
    }

    /** 手机号前 7 位（号段 + 地区），异常看板「手机号段集中」用；不存完整号码 */
    public static function mobilePrefix(?string $mobile): ?string
    {
        $d = preg_replace('/\D/', '', (string) $mobile);

        return strlen((string) $d) >= 11 ? substr((string) $d, -11, 7) : null;
    }
}
