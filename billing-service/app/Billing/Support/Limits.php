<?php

namespace App\Billing\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/** 人工录入的上限（S13 低危 L1 / L2）：金额、数量、有效期、外部链接 */
final class Limits
{
    /** 单笔人工金额上限：1 亿元 */
    public const MAX_CENTS = 10_000_000_000;

    /** 单次赠送 / 加成数量上限：1 万亿（存储按 MB 计也够用，离整数溢出还有百万倍） */
    public const MAX_QTY = 1_000_000_000_000;

    /** 有效期最多给 10 年；库里是 TIMESTAMP（到 2038-01-19），最晚不过 2037-12-31，给宽限期留余地 */
    public static function date(?CarbonInterface $d, string $label = '有效期'): void
    {
        $max = now()->addYears(10)->endOfDay()->min(Carbon::parse('2037-12-31 23:59:59'));
        if ($d !== null && $d->gt($max)) {
            throw BillingException::invalid('EXPIRES_AT_TOO_FAR', $label.'最晚到 '.$max->toDateString(), ['max' => $max->toDateString()]);
        }
    }

    public static function cents(int $cents): void
    {
        if (abs($cents) > self::MAX_CENTS) {
            throw BillingException::invalid('AMOUNT_TOO_LARGE', '单笔金额不能超过 1 亿元', ['max_cents' => self::MAX_CENTS]);
        }
    }

    /**
     * 外部链接（回单、发票）：只认 http / https 的公网地址，不带账号口令，不指向本机、内网和云厂商元数据地址。
     * 服务端不会去访问它，只防平台人员点开时被带到别处；不做域名解析。
     */
    public static function publicUrl(?string $url): bool
    {
        $url = (string) $url;
        if ($url === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $url) || ! preg_match('#^https?://#i', $url)) {
            return false;
        }
        $p = parse_url($url);
        if (! is_array($p) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) {
            return false;
        }
        $host = rtrim(strtolower($p['host']), '.');
        if (str_starts_with($host, '[')) {
            $ip = trim($host, '[]');
            // ::ffff:10.0.0.1 这类「套着 IPv4 的 IPv6」没有正常用途，一律不收
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
                && ! preg_match('/^(::|64:ff9b:|2002:)/', $ip);
        }
        // 最后一段是数字：浏览器会当成 IPv4（含 0x7f.1、2130706433 这些写法），只认标准点分十进制的公网地址
        $last = substr((string) strrchr('.'.$host, '.'), 1);
        if (preg_match('/^(\d+|0x[0-9a-f]*)$/', $last)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false
                && ! preg_match('/^100\.(6[4-9]|[7-9]\d|1[01]\d|12[0-7])\./', $host);
        }

        // 域名：必须带点；%、全角等非域名字符一律不收（中文域名请用 xn-- 形式）
        return preg_match('/^([a-z0-9_]([a-z0-9_-]*[a-z0-9_])?\.)+[a-z][a-z0-9-]*$/', $host) === 1
            && ! preg_match('/(^|\.)(localhost|local|internal|intranet|lan|home|corp|localdomain|arpa)$/', $host);
    }
}
