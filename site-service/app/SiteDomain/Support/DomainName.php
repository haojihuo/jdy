<?php

namespace App\SiteDomain\Support;

use App\Site\Support\SiteException;

/** 域名规范化（小写 punycode）与拒绝清单（契约 51 §2）。 */
final class DomainName
{
    private const RESERVED = ['local', 'localhost', 'localdomain', 'internal', 'intranet', 'private', 'lan', 'home', 'corp', 'test', 'example', 'invalid',
        'onion', 'arpa', 'alt', 'example.com', 'example.net', 'example.org'];

    private const DEMO = ['example.com', 'example.net', 'example.org'];

    private const TEXT = [
        'empty' => '请填写域名', 'has_scheme' => '只填域名，不要带 http:// 或 https://', 'has_port' => '域名不能带端口', 'has_path' => '只填域名，不要带后面的路径',
        'has_space' => '域名里不能有空格或看不见的字符', 'wildcard' => '不支持泛域名（*），请填具体的域名', 'ip' => '不能填 IP 地址，请填域名',
        'single_label' => '域名不完整，例如 www.example.cn', 'bad_chars' => '域名里有不允许的字符', 'too_long' => '域名太长了', 'bad_tld' => '域名后缀不对，请检查拼写',
        'reserved' => '这是内网或保留域名，不能绑定', 'public_suffix' => '这是公共后缀，不是你注册的域名', 
        'platform_in_use' => '这个域名是平台自己在用的，不能绑到官网', 'platform_official' => '这是平台自己的域名，只有平台官方企业能绑，请换成贵公司自己的域名',
    ];

    private function __construct(public readonly string $ascii, public readonly string $display, public readonly string $zone) {}

    /**
     * @param  ?\Closure(string): ?string  $platform  平台域名检查：给规范化后的域名，返回拒绝原因或 null（CdnSettings::platformProblem）
     */
    public static function parse(mixed $input, ?\Closure $platform = null, bool $allowDemo = false): self
    {
        if (! is_string($input) || trim($input, " \t") === '') {
            self::bad('empty');
        }
        $s = trim($input, " \t");
        if (! mb_check_encoding($s, 'UTF-8') || preg_match('/[\s\p{C}\p{Z}]/u', $s) === 1) {
            self::bad('has_space');
        }
        if (strlen($s) > 1000) {
            self::bad('too_long');
        }
        if (str_contains($s, '://') || str_starts_with($s, '//')) {
            self::bad('has_scheme');
        }
        if (filter_var(trim($s, '[]'), FILTER_VALIDATE_IP) !== false || preg_match('/^(0x[0-9a-f]+|\d+)(\.(0x[0-9a-f]+|\d+)){0,3}\.?$/i', $s) === 1) {
            self::bad('ip');
        }
        if (preg_match('#[/\\\\?\#]#', $s) === 1) {
            self::bad('has_path');
        }
        if (str_contains($s, ':')) {
            self::bad('has_port');
        }
        if (str_contains($s, '*')) {
            self::bad('wildcard');
        }
        $info = [];
        $a = idn_to_ascii($s, IDNA_NONTRANSITIONAL_TO_ASCII | IDNA_USE_STD3_RULES | IDNA_CHECK_BIDI | IDNA_CHECK_CONTEXTJ, INTL_IDNA_VARIANT_UTS46, $info);
        if ($a === false || ($info['errors'] ?? 0) !== 0) {
            self::bad(strlen($s) > 253 ? 'too_long' : 'bad_chars');
        }
        $a = strtolower($a);
        if (str_ends_with($a, '.')) {
            $a = substr($a, 0, -1);
        }
        if (strlen($a) > 200) {   // 留出 _jdy-site. 前缀和证书 CN 的余量
            self::bad('too_long');
        }
        if (! str_contains($a, '.')) {
            self::bad('single_label');
        }
        foreach (explode('.', $a) as $label) {
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $label) !== 1) {
                self::bad('bad_chars');
            }
        }
        // 规范化以后再查一次 IP（全角数字等会在这里变成 IP）
        if (filter_var($a, FILTER_VALIDATE_IP) !== false || preg_match('/(^|\.)(0x[0-9a-f]+|\d+)$/', $a) === 1) {
            self::bad('ip');
        }
        $demo = $allowDemo && self::under($a, self::DEMO) && ! in_array($a, self::DEMO, true);
        if (! $demo && self::under($a, self::RESERVED)) {
            self::denied('reserved');
        }
        if ($platform !== null && ($why = $platform($a)) !== null) {
            self::denied($why);
        }
        $ps = PublicSuffix::split($a);
        if ($ps['zone'] === null) {
            self::denied('public_suffix');
        }
        if (! $ps['known']) {
            self::bad('bad_tld');
        }
        $display = idn_to_utf8($a, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46);

        return new self($a, $display === false ? $a : $display, $ps['zone']);
    }

    /** 演示用域名（example.*） */
    public static function isDemo(string $ascii): bool
    {
        return self::under($ascii, self::DEMO);
    }

    /** @param  list<string>  $list */
    public static function under(string $domain, array $list): bool
    {
        foreach ($list as $x) {
            $x = strtolower(trim((string) $x, " .\t"));
            if ($x !== '' && ($domain === $x || str_ends_with($domain, '.'.$x))) {
                return true;
            }
        }

        return false;
    }

    /** 备案号：去空格、统一大写；格式不对返回 null */
    public static function icp(mixed $v): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $v = str_ireplace('icp', 'ICP', (string) preg_replace('/\s+/u', '', $v));

        return preg_match('/^[\x{4e00}-\x{9fa5}]{1,2}ICP(备|证)\d{5,12}号(-\d{1,4})?$/u', $v) === 1 ? $v : null;
    }

    private static function bad(string $reason): never
    {
        throw new SiteException(422, 'DOMAIN_INVALID', self::TEXT[$reason], ['reason' => $reason]);
    }

    private static function denied(string $reason): never
    {
        throw new SiteException(422, 'DOMAIN_NOT_ALLOWED', self::TEXT[$reason], ['reason' => $reason]);
    }
}
