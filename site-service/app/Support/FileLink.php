<?php

namespace App\Support;

/**
 * 公开网页里的附件地址签名（S06-10）。和网关 App\Support\Jdy2\Jdy2FileLink、oss-service App\Support\Jdy2FileLink 同一套算法，改一处要改三处。
 *
 * 官网页面是静态文件，谁都能看、放多久不一定，几小时就过期的地址用不了。企业把某条记录的图片放上官网，就是决定公开这一张，
 * 所以这里签「不过期」的地址（到期时间写 0），只对这一个文件有效；文件删掉以后照样打不开。
 * 没配钥匙（JDY2_OSS_LINK_KEY）时原样返回。
 */
final class FileLink
{
    private const PATTERN = '#(/storage/)((?:[A-Za-z0-9_-]{1,64}/){4,6}[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?:\.[A-Za-z0-9]{1,10})?)(\?jt=[A-Za-z0-9_-]{1,80})?#';

    /** 合同、凭证、签名这几类任何时候都不放上公开网页 */
    private const NEVER = ['approval-signature', 'company-contract', 'company-contract-voucher', 'billing-receipt'];

    public static function forever(string $text): string
    {
        $key = (string) config('site.file_link_key', '');
        if ($key === '' || ! str_contains($text, '/storage/')) {
            return $text;
        }
        $out = preg_replace_callback(self::PATTERN, static function (array $m) use ($key): string {
            if (in_array(explode('/', $m[2])[1], self::NEVER, true)) {
                return $m[1].$m[2];
            }
            $mac = hash_hmac('sha256', $m[2].'|0', $key, true);

            return $m[1].$m[2].'?jt=0-'.rtrim(strtr(base64_encode(substr($mac, 0, 18)), '+/', '-_'), '=');
        }, $text);

        return is_string($out) ? $out : $text;
    }
}
