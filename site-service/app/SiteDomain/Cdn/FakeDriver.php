<?php

namespace App\SiteDomain\Cdn;

use App\SiteDomain\Models\CdnResource;
use Carbon\CarbonImmutable;

/** 模拟驱动（开发默认）：不发任何网络请求，状态都记在登记行里。证书 20 秒后「签好」。 */
class FakeDriver implements CdnDriver
{
    public function name(): string
    {
        return 'fake';
    }

    public function simulated(): bool
    {
        return true;
    }

    public function testConnection(): array
    {
        $step = static fn (string $k, string $l, string $m = '模拟数据'): array => ['key' => $k, 'label' => $l, 'ok' => true, 'message' => $m];

        return ['ok' => true, 'steps' => [$step('account', '账号', '模拟驱动：没有连接真实 CDN'), $step('clusters', '集群'), $step('packages', '已购套餐'), $step('traffic_packages', '已购流量包'), $step('pricing', '按量报价')]]
            + $this->quota() + ['pricing' => [], 'waf_templates' => [], 'error' => null];
    }

    public function quota(): array
    {
        return [
            'clusters' => [['id' => 'fake-cluster', 'name' => '模拟集群']],
            'packages' => [['id' => 'fake-package', 'name' => '模拟套餐', 'kind' => 'package', 'billing_method' => 'package', 'cluster_ids' => ['fake-cluster'], 'expires_at' => null, 'status' => 'active']],
        ];
    }

    public function ensureSite(CdnResource $server, string $domain, array $settings): void
    {
        if ($server->status !== 'ready') {
            $id = 'fake-srv-'.$server->id;
            $server->update(['remote_id' => $id, 'cname' => substr(sha1($id), 0, 10).'.simulated-cdn.invalid', 'status' => 'ready']);
        }
    }

    public function adoptSite(CdnResource $server): bool
    {
        return $server->remote_id !== null;
    }

    public function addDomain(CdnResource $server, CdnResource $domain): void
    {
        $domain->update(['remote_id' => 'fake-dom-'.$domain->id, 'server_remote_id' => $server->remote_id, 'status' => 'ready']);
    }

    public function removeDomain(CdnResource $server, CdnResource $domain): void {}

    public function checkDns(CdnResource $server, string $domain): array
    {
        return ['matches' => null, 'message' => '模拟驱动不检查'];
    }

    public function requestCert(CdnResource $server, CdnResource $cert, string $domain, string $email): void
    {
        if ($cert->remote_id === null) {
            $cert->update(['remote_id' => 'fake-cert-'.$cert->id, 'server_remote_id' => $server->remote_id, 'status' => 'ready', 'submitted_at' => now(),
                'meta' => ['ready_at' => now()->addSeconds(20)->timestamp, 'expires' => now()->addDays(90)->timestamp]]);
        }
    }

    public function applyOrigin(CdnResource $server, array $origin): string
    {
        return (string) ($origin['host_header'] ?? '');
    }

    public function adoptCert(CdnResource $server, CdnResource $cert, string $domain): bool
    {
        return $cert->remote_id !== null;
    }

    public function certStatus(CdnResource $cert): array
    {
        $ok = (int) $cert->meta('ready_at', 0) <= now()->timestamp;

        return ['status' => $ok ? 'issued' : 'pending', 'expires_at' => $ok ? CarbonImmutable::createFromTimestamp((int) $cert->meta('expires', 0)) : null, 'message' => ''];
    }

    public function renewCert(CdnResource $cert): void
    {
        $cert->putMeta(['expires' => now()->addDays(90)->timestamp]);
    }

    public function bindCert(CdnResource $server, CdnResource $cert): void
    {
        $server->putMeta(['certs' => array_values(array_unique([...(array) $server->meta('certs', []), $cert->remote_id]))]);
    }

    public function unbindCert(CdnResource $server, CdnResource $cert): void
    {
        $server->putMeta(['certs' => array_values(array_diff((array) $server->meta('certs', []), [$cert->remote_id]))]);
    }

    public function setRedirect(CdnResource $server, bool $https): void {}

    public function setRequestHeader(CdnResource $server, CdnResource $header, string $name, string $value, array $domains = []): void
    {
        $header->update(['remote_id' => 'fake-hdr-'.$header->id, 'server_remote_id' => $server->remote_id, 'status' => 'ready']);
    }

    public function removeRequestHeader(CdnResource $server, CdnResource $header): void {}

    public function setSecurity(CdnResource $server, array $settings): array
    {
        return [];
    }

    public function setCache(CdnResource $server, int $htmlTtl, int $assetTtl): void {}

    public function deleteCert(CdnResource $cert): void {}

    public function deleteSite(CdnResource $server): void {}

    public function egressIps(CdnResource $server): array
    {
        return ['127.0.0.1'];
    }

    public function purge(CdnResource $server, string $url): void {}

    public function hostTraffic(CdnResource $server, string $day): array
    {
        return [];
    }

    public function whitelistFind(string $domain): ?array
    {
        return null;
    }

    public function whitelistSubmit(CdnResource $server, string $domain): void {}
}
