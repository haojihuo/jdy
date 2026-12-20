<?php

namespace App\SiteDelegate\Services;

/**
 * 网关 → 本服务的代建头签名（网关 Jdy2SiteDelegateController 用同一算法，改一边必须改另一边）。
 *
 *   key     = HMAC-SHA256("jdy2-site-delegate-v1", SITE_GATEWAY_TOKEN)
 *   payload = "v1\n<grant_no>\n<客户企业>\n<服务商员工 user_id>\n<服务商企业>\n<服务商企业里的角色>\n<ts>\n<METHOD>\n<路径（无前导 /、无查询串）>"
 *   sig     = HMAC-SHA256(payload, key)（十六进制）
 *
 * 网关口令本身已经只有网关有；签名再把「这是哪张授权、哪个人、哪条路径」绑死，S1 的普通转发即使误把浏览器头带过来也伪造不了代建身份，
 * 一次请求的签名也挪不到别的路径 / 方法上用。
 */
final class DelegateSignature
{
    public const HEADER_GRANT = 'X-Site-Delegate-Grant';

    public const HEADER_PARTNER_COMPANY = 'X-Site-Delegate-Partner-Company';

    public const HEADER_ROLE = 'X-Site-Delegate-Role';

    public const HEADER_TS = 'X-Site-Delegate-Ts';

    public const HEADER_SIG = 'X-Site-Delegate-Sig';

    /** 网关给代建请求的 X-Company-Role（S1 的 site.admin 不认它 → 本模块中间件没挂上时一律 403，fail-closed） */
    public const ROLE_MARKER = 'site_delegate';

    public const ALL_HEADERS = [self::HEADER_GRANT, self::HEADER_PARTNER_COMPANY, self::HEADER_ROLE, self::HEADER_TS, self::HEADER_SIG];

    public static function sign(string $gatewayToken, string $grantNo, int $companyId, int $userId, int $partnerCompanyId, string $role, int $ts, string $method, string $path): string
    {
        return hash_hmac('sha256', self::payload($grantNo, $companyId, $userId, $partnerCompanyId, $role, $ts, $method, $path), self::key($gatewayToken));
    }

    public static function verify(string $gatewayToken, string $sig, string $grantNo, int $companyId, int $userId, int $partnerCompanyId, string $role, int $ts, string $method, string $path): bool
    {
        if ($gatewayToken === '' || $sig === '' || preg_match('/^[a-f0-9]{64}$/', $sig) !== 1) {
            return false;
        }

        return hash_equals(self::sign($gatewayToken, $grantNo, $companyId, $userId, $partnerCompanyId, $role, $ts, $method, $path), $sig);
    }

    public static function normalizePath(string $path): string
    {
        $path = (string) preg_replace('#/{2,}#', '/', $path);

        return trim(explode('?', $path, 2)[0], '/');
    }

    private static function key(string $gatewayToken): string
    {
        return hash_hmac('sha256', 'jdy2-site-delegate-v1', $gatewayToken);
    }

    private static function payload(string $grantNo, int $companyId, int $userId, int $partnerCompanyId, string $role, int $ts, string $method, string $path): string
    {
        return implode("\n", ['v1', $grantNo, (string) $companyId, (string) $userId, (string) $partnerCompanyId, $role, (string) $ts, strtoupper($method), self::normalizePath($path)]);
    }
}
