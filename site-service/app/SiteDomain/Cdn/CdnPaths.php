<?php

namespace App\SiteDomain\Cdn;

/**
 * 007CDN 允许调用的接口，写死在代码里（契约 51 §3）。不在表里的一律抛错，包括所有下单、购买、支付、续费、退款、按量开通、
 * 切换计费来源、游戏盾、DNS 托管、代理接口。新增条目必须同时改测试 CdnPathsTest。
 */
final class CdnPaths
{
    private const ID = '[A-Za-z0-9_-]{1,64}';

    public const ALLOW = [
        ['GET', '/open/user/profile'],
        ['GET', '/open/user/clusters/available'],
        ['GET', '/open/user/packages/my'],
        ['GET', '/open/user/traffic-packages'],
        ['GET', '/open/user/cluster-pricing'],
        ['GET', '/open/user/waf/templates'],
        ['GET', '/open/user/logs/access/ranking'],
        ['GET', '/open/user/servers'],
        ['POST', '/open/user/servers'],
        ['DELETE', '/open/user/servers/{id}'],
        ['GET', '/open/user/servers/{id}/domains'],
        ['POST', '/open/user/servers/{id}/domains'],
        ['DELETE', '/open/user/servers/{id}/domains/{id}'],
        ['GET', '/open/user/servers/{id}/http'],
        ['PUT', '/open/user/servers/{id}/http'],
        ['GET', '/open/user/servers/{id}/https'],
        ['PUT', '/open/user/servers/{id}/https'],
        ['GET', '/open/user/servers/{id}/origins'],
        ['PUT', '/open/user/servers/{id}/origins/{id}'],
        ['GET', '/open/user/servers/{id}/origin-egress'],
        ['GET', '/open/user/servers/{id}/headers'],
        ['POST', '/open/user/servers/{id}/headers'],
        ['PUT', '/open/user/servers/{id}/headers/{id}'],
        ['DELETE', '/open/user/servers/{id}/headers/{id}'],
        ['PUT', '/open/user/servers/{id}/cc-protection'],
        ['POST', '/open/user/servers/{id}/waf/apply-template'],
        ['PUT', '/open/user/servers/{id}/config/cache'],
        ['POST', '/open/user/servers/{id}/cache/purge'],
        ['POST', '/open/user/servers/{id}/check-dns'],
        ['GET', '/open/user/certificates'],
        ['POST', '/open/user/certificates/letsencrypt'],
        ['GET', '/open/user/certificates/{id}/detail'],
        ['POST', '/open/user/certificates/{id}/renew'],
        ['DELETE', '/open/user/certificates/{id}'],
        ['GET', '/open/user/domain-whitelist/requests'],
        ['POST', '/open/user/domain-whitelist/requests'],
    ];

    public static function assert(string $method, string $path): void
    {
        foreach (self::ALLOW as [$m, $p]) {
            if ($m === $method && preg_match('#^'.str_replace('\{id\}', self::ID, preg_quote($p, '#')).'$#D', $path) === 1) {
                return;
            }
        }
        throw new CdnError('CDN_PATH_FORBIDDEN', '不允许调用的 CDN 接口：'.$method.' '.mb_substr((string) preg_replace('/[^\x21-\x7E]/', '?', $path), 0, 120));
    }

    public static function id(string $id): string
    {
        if (preg_match('/^'.self::ID.'$/D', $id) !== 1) {
            throw new CdnError('CDN_SCHEMA', 'CDN 返回的资源号格式不对');
        }

        return $id;
    }
}
