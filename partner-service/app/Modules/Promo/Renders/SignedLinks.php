<?php

namespace App\Modules\Promo\Renders;

/**
 * 下载签名链接：{download_base}/{kind}/{id}?exp=<时间戳>&sig=<hex>
 *   sig = HMAC-SHA256(APP_KEY 派生的秘钥, "<kind>:<id>:<owner>:<exp>")，owner 是签发时校验过的主体（平台为 0）。
 * 签发前接口已经校验过「这条视频是你的」（A 服务商拿不到 B 的链接）；链接短时效（PROMO_DOWNLOAD_TTL，默认 10 分钟），
 * 浏览器直接 <a href> 下载，不用带登录头。
 */
final class SignedLinks
{
    public const KINDS = ['render', 'preview', 'cover'];

    public static function make(string $kind, int $id, int $owner, ?int $ttl = null, ?int $now = null): array
    {
        $exp = ($now ?? time()) + ($ttl ?? (int) config('promo.download_ttl', 600));
        $sig = self::sig($kind, $id, $owner, $exp);

        return ['url' => config('promo.download_base').'/'.$kind.'/'.$id.'?'.http_build_query(['o' => $owner, 'exp' => $exp, 'sig' => $sig]),
            'expires_at' => date(DATE_ATOM, $exp)];
    }

    public static function verify(string $kind, int $id, int $owner, string $exp, string $sig, ?int $now = null): bool
    {
        if (! in_array($kind, self::KINDS, true) || ! ctype_digit($exp) || ! preg_match('/^[0-9a-f]{64}$/', $sig)) {
            return false;
        }
        if ((int) $exp < ($now ?? time())) {
            return false;
        }

        return hash_equals(self::sig($kind, $id, $owner, (int) $exp), $sig);
    }

    private static function sig(string $kind, int $id, int $owner, int $exp): string
    {
        return hash_hmac('sha256', $kind.':'.$id.':'.$owner.':'.$exp, self::key());
    }

    private static function key(): string
    {
        $k = (string) config('app.key');
        if (str_starts_with($k, 'base64:')) {
            $k = (string) base64_decode(substr($k, 7));
        }

        return hash_hmac('sha256', 'jdy2-promo-download', $k);
    }
}
