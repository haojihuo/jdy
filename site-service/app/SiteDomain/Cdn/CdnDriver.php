<?php

namespace App\SiteDomain\Cdn;

use App\SiteDomain\Models\CdnResource;

/**
 * CDN 驱动。约定：
 *   - 只操作 site_cdn_resources 里登记过的资源（用登记行传进来，不收裸 ID）；
 *   - 每个写操作都可重入：先查现状，已经是目标状态就直接返回；
 *   - 同一个 CDN 网站的写操作由调用方加锁（CdnLock）；失败抛 CdnError。
 */
interface CdnDriver
{
    public function name(): string;

    public function simulated(): bool;

    /** 只读自检：账号、集群、套餐、报价、WAF 模板 */
    public function testConnection(): array;

    /** @return array{packages: list<array>, clusters: list<array>} */
    public function quota(): array;

    /** 确保网站存在（填好 remote_id、cname）。$domain = 创建时必须带的第一个域名 */
    public function ensureSite(CdnResource $server, string $domain, array $settings): void;

    /**
     * 核对网站的源站（协议、地址、端口、回源 Host），不一致就改。$origin.host_header 空 = 不指定（要保留访客 Host）
     *
     * @return string CDN 上现在的 host_header
     */
    public function applyOrigin(CdnResource $server, array $origin): string;

    /** 上次建网站结果不明时按登记名找回来（只找不建）。找到返回 true 并填好 remote_id */
    public function adoptSite(CdnResource $server): bool;

    /** 确保域名挂在网站上（填好登记行） */
    public function addDomain(CdnResource $server, CdnResource $domain): void;

    public function removeDomain(CdnResource $server, CdnResource $domain): void;

    /** @return array{matches: ?bool, message: string} */
    public function checkDns(CdnResource $server, string $domain): array;

    /** 申请 http-01 免费证书；重入时先找有没有申请成功过的 */
    public function requestCert(CdnResource $server, CdnResource $cert, string $domain, string $email): void;

    /** 上次申请结果不明时找回来（只找不申请） */
    public function adoptCert(CdnResource $server, CdnResource $cert, string $domain): bool;

    /** @return array{status: 'pending'|'issued'|'failed', expires_at: ?\Carbon\CarbonImmutable, message: string} */
    public function certStatus(CdnResource $cert): array;

    public function renewCert(CdnResource $cert): void;

    /** 把证书并进网站的 certificate_ids（先读后写、写完再核对），开 443 */
    public function bindCert(CdnResource $server, CdnResource $cert): void;

    /** 从 certificate_ids 里拿掉（别家的保留） */
    public function unbindCert(CdnResource $server, CdnResource $cert): void;

    public function setRedirect(CdnResource $server, bool $https): void;

    /** 回源密钥头等请求头：有就改值，没有就建。$domains 空 = 全站 */
    public function setRequestHeader(CdnResource $server, CdnResource $header, string $name, string $value, array $domains = []): void;

    public function removeRequestHeader(CdnResource $server, CdnResource $header): void;

    /** @return list<string> 没能打开的项（权益不足等），不算失败 */
    public function setSecurity(CdnResource $server, array $settings): array;

    public function setCache(CdnResource $server, int $htmlTtl, int $assetTtl): void;

    public function deleteCert(CdnResource $cert): void;

    public function deleteSite(CdnResource $server): void;

    /** @return list<string> */
    public function egressIps(CdnResource $server): array;

    public function purge(CdnResource $server, string $url): void;

    /** 按访问域名的流量。 @return list<array{host: string, bytes: int, requests: int}> */
    public function hostTraffic(CdnResource $server, string $day): array;

    /**
     * 过白：已经提交过返回结果，没有返回 null。一个域名可能对应几个机房，status 取最差的一个（没通过 > 还在等 > 其他）。
     *
     * @return array{status: string, text: string}|null text = 每个机房的状态和对方写的原因，给平台看
     */
    public function whitelistFind(string $domain): ?array;

    public function whitelistSubmit(CdnResource $server, string $domain): void;
}
