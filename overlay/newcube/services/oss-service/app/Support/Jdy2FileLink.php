<?php

namespace App\Support;

/**
 * 附件短期地址的校验（S06-1 / S06-10）。和网关的 App\Support\Jdy2\Jdy2FileLink、site-service 的 App\Support\FileLink 同一套算法，改一处要改三处。
 *   ?jt=<到期时间 36 进制>-<签名>     到期时间 0 = 不过期，只有官网发布出去的图用
 */
final class Jdy2FileLink
{
    public static function key(): string
    {
        $key = (string) config('jdy2_oss.link_key', '');
        if ($key !== '') {
            return $key;
        }
        $raw = (string) config('oss.raw_token', '');

        return $raw === '' ? '' : hash_hmac('sha256', 'jdy2-oss-link', $raw);
    }

    public static function sign(string $objectKey, int $expires): string
    {
        $mac = hash_hmac('sha256', $objectKey.'|'.$expires, self::key(), true);

        return base_convert((string) $expires, 10, 36).'-'.rtrim(strtr(base64_encode(substr($mac, 0, 18)), '+/', '-_'), '=');
    }

    /** 还能用多少秒；null = 没签、签错或过期 */
    public static function remaining(string $objectKey, string $token): ?int
    {
        if (self::key() === '' || preg_match('/^([0-9a-z]{1,10})-[A-Za-z0-9_-]{24}$/', $token, $m) !== 1) {
            return null;
        }
        $expires = (int) base_convert($m[1], 36, 10);
        if (! hash_equals(self::sign($objectKey, $expires), $token)) {
            return null;
        }
        if ($expires === 0) {
            return 604800;
        }

        return $expires > time() ? $expires - time() : null;
    }

    /** 业务域：路径第二段；只有「企业/年/月/日/文件」五段时没有 */
    public static function domain(string $objectKey): ?string
    {
        $p = explode('/', $objectKey);

        return count($p) >= 6 ? $p[1] : null;
    }
}
