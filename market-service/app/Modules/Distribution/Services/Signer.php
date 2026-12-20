<?php

namespace App\Modules\Distribution\Services;

/**
 * 分销码与签名令牌（Q4-分销接口.md §2）。
 *   分销码 code = 10 位随机 [a-z0-9] + 6 位校验（hmac_sha256(key, "dist-code|<前 10 位>") 转 base36 取前 6 位）。改一个字符就校验不过。
 *   令牌 token  = v1.{code}.{product_id}.{clicked_ts}.{sig}，sig = hmac_sha256(key, "v1|code|product_id|clicked_ts") 前 32 位 hex；30 天有效。
 * key = MARKET_DISTRIBUTION_SIGN_KEY，没配时由 APP_KEY 派生。不打印、不出接口。
 */
final class Signer
{
    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

    private static function key(): string
    {
        $k = (string) config('market_distribution.sign_key', '');

        return $k !== '' ? $k : hash_hmac('sha256', 'jdy2-dist', (string) config('app.key'));
    }

    private static function check(string $head): string
    {
        $h = hash_hmac('sha256', 'dist-code|'.$head, self::key());
        $b36 = base_convert(substr($h, 0, 12), 16, 36);

        return substr(str_pad($b36, 6, '0', STR_PAD_LEFT), 0, 6);
    }

    public static function newCode(): string
    {
        $head = '';
        for ($i = 0; $i < 10; $i++) {
            $head .= self::ALPHABET[random_int(0, 35)];
        }

        return $head.self::check($head);
    }

    public static function validCode(string $code): bool
    {
        if (! preg_match('/^[a-z0-9]{16}$/', $code)) {
            return false;
        }

        return hash_equals(self::check(substr($code, 0, 10)), substr($code, 10));
    }

    public static function token(string $code, int $productId, int $ts): string
    {
        return 'v1.'.$code.'.'.$productId.'.'.$ts.'.'.self::sig($code, $productId, $ts);
    }

    private static function sig(string $code, int $productId, int $ts): string
    {
        return substr(hash_hmac('sha256', 'v1|'.$code.'|'.$productId.'|'.$ts, self::key()), 0, 32);
    }

    /**
     * 验令牌：格式、签名、分销码校验、没过期（≤ 归因天数）、不是未来时间（允许 5 分钟时钟偏差）。
     *
     * @return array{code:string, product_id:int, ts:int}|null
     */
    public static function parse(string $token, int $now): ?array
    {
        $p = explode('.', trim($token));
        if (count($p) !== 5 || $p[0] !== 'v1' || ! ctype_digit($p[2]) || ! ctype_digit($p[3]) || ! preg_match('/^[0-9a-f]{32}$/', $p[4])) {
            return null;
        }
        [, $code, $pid, $ts, $sig] = $p;
        if (! self::validCode($code) || ! hash_equals(self::sig($code, (int) $pid, (int) $ts), $sig)) {
            return null;
        }
        $days = (int) config('market_distribution.attribution_days', 30);
        if ((int) $ts > $now + 300 || (int) $ts < $now - $days * 86400) {
            return null;
        }

        return ['code' => $code, 'product_id' => (int) $pid, 'ts' => (int) $ts];
    }
}
