<?php

declare(strict_types=1);

namespace Jdy2\Release;

/**
 * 认自己在哪个环境（契约 67 §0-3）。配置（JDY2_RELEASE_SITE）和本机网卡地址两样都要对得上，才算认得出；
 * 认不出 = null，凡是会冻结、会删数据的动作一律拒绝。不联网，不读口令。
 */
final class Site
{
    public const DEV = 'dev';

    public const PROD = 'prod';

    /** 写死：每个环境的机器自己网卡上应该有的地址 */
    private const HOSTS = [
        self::DEV => ['64.83.33.218'],
        self::PROD => ['172.16.0.6', '172.16.0.7', '172.16.0.8', '172.16.0.9'],
    ];

    /** @var list<string>|null 只给测试用 */
    public static ?array $fakeAddresses = null;

    public static function detect(?string $configured): ?string
    {
        $c = strtolower(trim((string) $configured));
        if (! isset(self::HOSTS[$c])) {
            return null;
        }
        $mine = self::addresses();
        $hit = [];
        foreach (self::HOSTS as $site => $ips) {
            if (array_intersect($ips, $mine) !== []) {
                $hit[] = $site;
            }
        }

        return $hit === [$c] ? $c : null;
    }

    /** @return list<string> */
    private static function addresses(): array
    {
        if (self::$fakeAddresses !== null) {
            return self::$fakeAddresses;
        }
        $out = [];
        foreach ((array) (function_exists('net_get_interfaces') ? @net_get_interfaces() : []) as $if) {
            foreach ((array) ($if['unicast'] ?? []) as $u) {
                if (isset($u['address']) && filter_var($u['address'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $out[] = (string) $u['address'];
                }
            }
        }

        return array_values(array_unique($out));
    }
}
