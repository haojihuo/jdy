<?php

namespace App\SiteDomain\Cdn;

use App\SiteDomain\Models\CdnResource;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Support\PublicSuffix;
use App\SiteDomain\Support\Redact;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 007CDN 驱动。字段来自 user-api-guide.md（2.3.22）；文档响应样例大多是空对象，取值处做了多种写法兼容，
 * 认不出就抛 CDN_SCHEMA，不猜。待真实密钥验证的点见 product/sitedom-handoff/D1.md。
 */
class Cdn007Driver implements CdnDriver
{
    public function __construct(private readonly Cdn007Client $http) {}

    public function name(): string
    {
        return 'cdn007';
    }

    public function simulated(): bool
    {
        return false;
    }

    /** 允许的计费方式 → 已购清单接口。没有 pay_as_you_go：按量付费没有封顶 */
    public const BILLING = ['package' => ['/open/user/packages/my', '已购套餐'], 'traffic_package' => ['/open/user/traffic-packages', '已购流量包']];

    // ------------------------------------------------------------------ 只读自检

    public function testConnection(): array
    {
        $out = ['ok' => true, 'steps' => [], 'clusters' => [], 'packages' => [], 'pricing' => [], 'waf_templates' => [], 'error' => null];
        $run = function (string $key, string $label, bool $must, \Closure $fn) use (&$out): bool {
            try {
                $out['steps'][] = ['key' => $key, 'label' => $label, 'ok' => true, 'message' => $fn()];

                return true;
            } catch (CdnError $e) {
                $out['steps'][] = ['key' => $key, 'label' => $label, 'ok' => false, 'message' => $e->getMessage()];
                if ($must) {
                    $out['ok'] = false;
                    $out['error'] ??= ['code' => $e->errorCode, 'message' => $e->getMessage()];
                }

                return false;
            }
        };
        if (! $run('account', '账号', true, function (): string {
            $this->http->get('/open/user/profile');

            return '密钥可用';
        })) {
            return $out;
        }
        $run('clusters', '集群', true, function () use (&$out): string {
            $out['clusters'] = $this->clusters();

            return count($out['clusters']).' 个可用集群';
        });
        foreach (self::BILLING as $method => [$path, $label]) {
            $run($method === 'package' ? 'packages' : 'traffic_packages', $label, true, function () use (&$out, $method): string {
                $l = $this->packages($method);
                array_push($out['packages'], ...$l);

                return count($l).' 个';
            });
        }
        $run('pricing', '按量报价', false, function () use (&$out): string {
            $out['pricing'] = array_map(static fn (array $r): array => ['id' => self::str($r, ['id']), 'cluster_id' => self::str($r, ['cluster_id']), 'name' => self::str($r, ['name', 'cluster_name'])],
                self::rows($this->http->get('/open/user/cluster-pricing')['data']));

            return count($out['pricing']).' 条报价';
        });
        $run('waf', 'WAF 模板', false, function () use (&$out): string {
            $out['waf_templates'] = array_map(static fn (array $r): array => ['id' => self::str($r, ['id', 'template_id']), 'name' => self::str($r, ['name', 'title'])],
                self::rows($this->http->get('/open/user/waf/templates')['data']));

            return count($out['waf_templates']).' 个模板';
        });

        return $out;
    }

    public function quota(): array
    {
        return ['clusters' => $this->clusters(), 'packages' => array_merge(...array_map($this->packages(...), array_keys(self::BILLING)))];
    }

    private function clusters(): array
    {
        return array_map(static fn (array $r): array => ['id' => self::str($r, ['id', 'cluster_id']), 'name' => self::str($r, ['name', 'cluster_name', 'title'])],
            self::rows($this->http->get('/open/user/clusters/available')['data']));
    }

    /**
     * 计费来源必须是本账号已购、还能用的实例。按量付费没有封顶，一律不收。
     * 保存设置时查一次，真的建网站之前再查一次。
     */
    public function assertBilling(string $method, string $source): void
    {
        if (! isset(self::BILLING[$method]) || $source === '') {
            throw new CdnError('CDN_BILLING_INVALID', '计费来源只能选已购的套餐或流量包（不支持按量付费）', true);
        }
        foreach ($this->packages($method) as $p) {
            if ($p['id'] !== $source) {
                continue;
            }
            if ($p['billing_method'] !== $method) {
                break;
            }
            if (in_array(strtolower((string) $p['status']), ['disabled', 'expired', 'used_up', 'deleted'], true)) {
                throw new CdnError('CDN_BILLING_INVALID', '选的「'.$p['name'].'」已停用、过期或用完，请换一个', true);
            }

            return;
        }
        throw new CdnError('CDN_BILLING_INVALID', '本账号的已购'.($method === 'package' ? '套餐' : '流量包').'里没有这一个，请重新测试连接后从下拉里选', true);
    }

    /** @return list<array<string, mixed>> kind 是 CDN 原样返回的（没给就按来自哪个列表）；billing_method 是保存时要用的值 */
    private function packages(string $method): array
    {
        $rows = self::rows($this->http->get(self::BILLING[$method][0], $method === 'traffic_package' ? ['page' => 1, 'page_size' => 100] : [])['data']);

        return array_map(static function (array $r) use ($method): array {
            $kind = self::str($r, ['kind']) ?: $method;
            $c = $r['cluster_ids'] ?? (isset($r['cluster_id']) ? [$r['cluster_id']] : []);

            return ['id' => self::str($r, ['id', 'user_package_id']),
                'name' => self::str($r, ['name', 'package_name', 'product_name', 'title']) ?: self::str((array) ($r['package'] ?? []), ['name']),
                'kind' => $kind, 'billing_method' => isset(self::BILLING[$kind]) ? $kind : $method, 'cluster_ids' => array_values(array_filter((array) $c, 'is_string')),
                'expires_at' => self::str($r, ['expires_at', 'expired_at', 'end_time', 'end_at']) ?: null, 'status' => self::str($r, ['status']) ?: null,
                'features' => array_values(array_filter((array) ($r['features'] ?? []), 'is_string'))];
        }, $rows);
    }

    // ------------------------------------------------------------------ 网站

    public function ensureSite(CdnResource $server, string $domain, array $settings): void
    {
        $this->own($server, 'server', false);
        if ($server->remote_id === null) {
            // 登记名带随机串，只有本系统会用；上次提交超时的话这里能找回来
            $found = $server->submitted_at !== null ? $this->findServerByName($server->name) : null;
            if ($found === null) {
                $this->assertBilling((string) $settings['billing_method'], (string) $settings['billing_source_id']);
                $server->update(['submitted_at' => now()]);
                $o = $settings['origin'];
                try {
                    $r = $this->http->write('POST', '/open/user/servers', [
                        'server' => ['name' => $server->name, 'cluster_id' => $settings['cluster_id']],
                        'domain' => $domain,
                        'http_ports' => [80],
                        'https_ports' => [],
                        'billing_method' => $settings['billing_method'],
                        'billing_source_id' => $settings['billing_source_id'],
                        'origin_config' => ['enabled' => true, 'protocol_policy' => 'auto', 'tls_mode' => 'compatible',
                            'origins' => [['scheme' => $o['scheme'], 'host' => $o['host'], 'port' => (int) $o['port'], 'weight' => 100, 'backup' => false]]],
                    ]);
                } catch (CdnError $e) {
                    if (! $e->uncertain) {
                        $server->update(['submitted_at' => null]);
                    }
                    throw $e;
                }
                $d = is_array($r['data']) ? ($r['data']['server'] ?? $r['data']) : [];
                $found = is_array($d) && self::str($d, ['id']) !== '' ? $d : $this->findServerByName($server->name);
            }
            if ($found === null) {
                throw new CdnError('CDN_SCHEMA', '网站已提交，但在 CDN 上还查不到', true);
            }
            $server->update(['remote_id' => CdnPaths::id(self::str($found, ['id'])), 'cname' => self::cname($found)]);
        }
        if ((string) $server->cname === '') {
            // full_cname 只写明在网站列表里有
            $row = $this->findServerByName($server->name);
            $c = $row !== null ? self::cname($row) : null;
            if ($c === null) {
                throw new CdnError('CDN_SCHEMA', 'CDN 没有返回接入地址（full_cname）', true);
            }
            $server->update(['cname' => $c]);
        }
        if ($server->status !== 'ready') {
            $server->update(['status' => 'ready']);
        }
    }

    public function applyOrigin(CdnResource $server, array $origin): string
    {
        $this->own($server, 'server');
        $base = '/open/user/servers/'.$server->remote_id.'/origins';
        $want = ['scheme' => $origin['scheme'], 'host' => $origin['host'], 'port' => (int) $origin['port']];
        $hh = strtolower((string) ($origin['host_header'] ?? ''));
        for ($i = 0; ; $i++) {
            $rows = self::rows($this->http->get($base)['data']);
            if (count($rows) !== 1) {
                // 我们只建一个源站；多了少了都是别人动过，不猜该改哪条
                throw new CdnError('CDN_ORIGIN_MISMATCH', 'CDN 网站上的源站不是 1 个（现在 '.count($rows).' 个），请到 CDN 后台核对', true);
            }
            $r = $rows[0];
            $a = parse_url(self::str($r, ['address'])) ?: [];   // 有的字段只写在 address 里
            $r = array_filter($r, static fn ($v): bool => $v !== null && $v !== '' && $v !== 0) + ['scheme' => $a['scheme'] ?? '', 'host' => trim($a['host'] ?? '', '[]'), 'port' => $a['port'] ?? 0];
            $now = strtolower(self::str($r, ['host_header']));
            $same = strtolower(self::str($r, ['scheme'])) === $want['scheme'] && strtolower(self::str($r, ['host'])) === $want['host'] && (int) ($r['port'] ?? 0) === $want['port'];
            if ($same && ($now === $hh || $i > 0)) {
                return $now;
            }
            if ($i > 0) {
                throw new CdnError('CDN_ORIGIN_MISMATCH', '源站改了，但 CDN 上读回来还是旧的', true);
            }
            $h = str_contains($want['host'], ':') ? '['.$want['host'].']' : $want['host'];
            $this->http->write('PUT', $base.'/'.CdnPaths::id(self::str($r, ['id'])), ['address' => $want['scheme'].'://'.$h.':'.$want['port']] + $want + ['host_header' => $hh, 'weight' => 100, 'backup' => false, 'status' => 'active']);
        }
    }

    public function adoptSite(CdnResource $server): bool
    {
        $this->own($server, 'server', false);
        if ($server->remote_id === null && $server->submitted_at !== null && ($row = $this->findServerByName($server->name)) !== null) {
            $server->update(['remote_id' => CdnPaths::id(self::str($row, ['id'])), 'cname' => self::cname($row)]);
        }

        return $server->remote_id !== null;
    }

    private function findServerByName(string $name): ?array
    {
        for ($p = 1; $p <= 5; $p++) {
            $rows = self::rows($this->http->get('/open/user/servers', ['page' => $p, 'page_size' => 50, 'keyword' => $name])['data']);
            foreach ($rows as $r) {
                if (($r['name'] ?? null) === $name && self::str($r, ['id']) !== '') {
                    return $r;
                }
            }
            if (count($rows) < 50) {
                break;
            }
        }

        return null;
    }

    private static function cname(array $r): ?string
    {
        $c = strtolower(rtrim(self::str($r, ['full_cname']), '.'));

        return preg_match('/^(?=.{4,253}$)([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*$/D', $c) === 1 ? $c : null;
    }

    public function deleteSite(CdnResource $server): void
    {
        if (! $this->adoptSite($server)) {
            return;
        }
        $this->own($server, 'server');
        // 保险：网站上还有别的域名就不删（可能是别人手工加的）
        try {
            $left = $this->domainRows($server);
        } catch (CdnError $e) {
            if ($e->errorCode === 'CDN_NOT_FOUND') {
                return;
            }
            throw $e;
        }
        $mine = CdnResource::query()->where(['driver' => $this->name(), 'kind' => 'domain', 'scope' => $server->scope])->pluck('name')->all();
        foreach ($left as $r) {
            if (! in_array(self::domainOf($r), $mine, true)) {
                throw new CdnError('CDN_SITE_NOT_EMPTY', 'CDN 网站上还有本系统没登记的域名，不删除');
            }
        }
        $this->ignore404(fn () => $this->http->write('DELETE', '/open/user/servers/'.$server->remote_id));
    }

    // ------------------------------------------------------------------ 域名

    /** @return list<array> */
    private function domainRows(CdnResource $server): array
    {
        $data = $this->http->get('/open/user/servers/'.$server->remote_id.'/domains')['data'];

        return array_map(static fn ($r): array => is_string($r) ? ['domain' => $r] : (array) $r, self::rawRows($data));
    }

    private static function domainOf(array $r): string
    {
        return strtolower(rtrim(self::str($r, ['domain', 'domain_name', 'name', 'host']), '.'));
    }

    private function findDomain(CdnResource $server, string $domain): ?array
    {
        foreach ($this->domainRows($server) as $r) {
            if (self::domainOf($r) === $domain) {
                return $r;
            }
        }

        return null;
    }

    public function addDomain(CdnResource $server, CdnResource $domain): void
    {
        $this->own($server, 'server');
        $this->own($domain, 'domain', false);
        $row = $this->findDomain($server, $domain->name);
        if ($row === null) {
            $domain->update(['submitted_at' => now()]);
            try {
                $this->http->write('POST', '/open/user/servers/'.$server->remote_id.'/domains', ['domains' => [$domain->name]]);
            } catch (CdnError $e) {
                // 409 / 400：可能是我们上一次其实成功了，也可能被 CDN 上别的账号占着——再查一次
                if (! in_array($e->errorCode, ['CDN_CONFLICT', 'CDN_REJECTED'], true) || ($row = $this->findDomain($server, $domain->name)) === null) {
                    throw $e->errorCode === 'CDN_CONFLICT' ? new CdnError('CDN_DOMAIN_CONFLICT', $e->getMessage(), false, 409) : $e;
                }
            }
            $row ??= $this->findDomain($server, $domain->name);
        }
        if ($row === null || self::str($row, ['id', 'domain_id']) === '') {
            throw new CdnError('CDN_SCHEMA', '域名已提交，但在 CDN 上还查不到', true);
        }
        $domain->update(['remote_id' => CdnPaths::id(self::str($row, ['id', 'domain_id'])), 'server_remote_id' => $server->remote_id, 'status' => 'ready']);
    }

    public function removeDomain(CdnResource $server, CdnResource $domain): void
    {
        $this->own($server, 'server');
        $this->own($domain, 'domain', false);
        // 只按登记过的域名找，拿现在的 ID（不信旧 ID）
        $row = $this->findDomain($server, $domain->name);
        if ($row === null) {
            return;
        }
        $id = CdnPaths::id(self::str($row, ['id', 'domain_id']));
        $this->ignore404(fn () => $this->http->write('DELETE', '/open/user/servers/'.$server->remote_id.'/domains/'.$id));
        if ($this->findDomain($server, $domain->name) !== null) {
            throw new CdnError('CDN_NOT_APPLIED', '域名解绑后在 CDN 上还能查到', true);
        }
    }

    public function checkDns(CdnResource $server, string $domain): array
    {
        $this->own($server, 'server');
        $d = $this->http->write('POST', '/open/user/servers/'.$server->remote_id.'/check-dns', ['domain' => $domain])['data'];
        $d = is_array($d) ? $d : [];
        $m = $d['matches'] ?? $d['matched'] ?? null;

        return ['matches' => is_bool($m) ? $m : null, 'message' => mb_substr(self::str($d, ['recommendation', 'message', 'error']), 0, 200)];
    }

    // ------------------------------------------------------------------ 证书

    public function requestCert(CdnResource $server, CdnResource $cert, string $domain, string $email): void
    {
        $this->own($server, 'server');
        $this->own($cert, 'certificate', false);
        if ($cert->remote_id !== null) {
            return;
        }
        if ($cert->submitted_at !== null) {
            if ($this->adoptCert($server, $cert, $domain)) {
                return;
            }
            // 上次不确定成没成：给列表一点时间，别马上重提浪费签发额度
            if ($cert->submitted_at->gt(now()->subMinutes(5))) {
                throw new CdnError('CDN_CERT_UNCERTAIN', '上次证书申请结果还没查到，稍后再看', true);
            }
        }
        $cert->update(['submitted_at' => now()]);
        $body = ['domain_names' => [$domain], 'server_id' => $server->remote_id, 'le_challenge_type' => 'http-01', 'auto_renew' => true];
        if ($email !== '') {
            $body['le_email'] = $email;
        }
        try {
            $r = $this->http->write('POST', '/open/user/certificates/letsencrypt', $body);
        } catch (CdnError $e) {
            if (! $e->uncertain) {
                $cert->update(['submitted_at' => null]);
            }
            throw $e;
        }
        $d = is_array($r['data']) ? ($r['data']['certificate'] ?? $r['data']) : [];
        $id = is_array($d) ? self::str($d, ['id', 'certificate_id']) : '';
        $id = $id !== '' ? CdnPaths::id($id) : $this->findCert($domain, CarbonImmutable::parse($cert->submitted_at));
        if ($id === null) {
            throw new CdnError('CDN_CERT_UNCERTAIN', '证书申请已提交，还没查到编号', true);
        }
        $cert->update(['remote_id' => $id, 'server_remote_id' => $server->remote_id, 'status' => 'ready']);
    }

    public function adoptCert(CdnResource $server, CdnResource $cert, string $domain): bool
    {
        $this->own($cert, 'certificate', false);
        if ($cert->remote_id === null && $cert->submitted_at !== null && ($id = $this->findCert($domain, CarbonImmutable::parse($cert->submitted_at))) !== null) {
            $cert->update(['remote_id' => $id, 'server_remote_id' => $server->remote_id, 'status' => 'ready']);
        }

        return $cert->remote_id !== null;
    }

    /** 只认：域名完全一致、在我们提交之后创建、没被别的登记行用着 */
    private function findCert(string $domain, CarbonImmutable $since): ?string
    {
        $rows = self::rows($this->http->get('/open/user/certificates', ['page' => 1, 'page_size' => 50, 'keyword' => $domain])['data']);
        foreach ($rows as $r) {
            $names = $r['domain_names'] ?? $r['domains'] ?? null;
            $names = is_string($names) ? (json_decode($names, true) ?? preg_split('/[\s,]+/', $names)) : $names;
            $id = self::str($r, ['id']);
            $at = self::time(self::str($r, ['created_at']));
            if ($id === '' || $at === null || $at->lt($since->subMinutes(2)) || array_map(static fn ($x): string => strtolower((string) $x), array_values((array) $names)) !== [$domain]) {
                continue;
            }
            if (! CdnResource::query()->where(['driver' => $this->name(), 'kind' => 'certificate', 'remote_id' => $id])->exists()) {
                return CdnPaths::id($id);
            }
        }

        return null;
    }

    public function certStatus(CdnResource $cert): array
    {
        $this->own($cert, 'certificate');
        $d = $this->http->get('/open/user/certificates/'.$cert->remote_id.'/detail')['data'];
        $d = is_array($d) ? (is_array($d['certificate'] ?? null) ? $d['certificate'] : $d) : [];
        $raw = strtolower(self::str($d, ['le_status', 'issue_status', 'status']));
        $exp = self::time(self::str($d, ['valid_to', 'expires_at', 'not_after', 'expired_at']));
        $msg = mb_substr(self::str($d, ['error_message', 'le_error', 'last_error', 'error', 'message']), 0, 200);
        $status = match (true) {
            in_array($raw, ['active', 'issued', 'valid', 'success', 'succeeded', 'normal', 'completed', 'ready'], true) && $exp !== null && $exp->isFuture() => 'issued',
            in_array($raw, ['failed', 'fail', 'error', 'invalid', 'rejected', 'revoked', 'expired', 'deleted'], true) => 'failed',
            default => 'pending',
        };
        if ($status === 'pending' && ! in_array($raw, ['pending', 'processing', 'issuing', 'applying', 'validating', 'queued', 'running', 'creating', 'renewing', 'waiting'], true)) {
            Log::info('site.cdn.cert_status_unknown', ['status' => mb_substr($raw, 0, 40), 'has_expiry' => $exp !== null]);
        }

        return ['status' => $status, 'expires_at' => $exp, 'message' => $msg];
    }

    public function renewCert(CdnResource $cert): void
    {
        $this->own($cert, 'certificate');
        $this->http->write('POST', '/open/user/certificates/'.$cert->remote_id.'/renew');
    }

    public function deleteCert(CdnResource $cert): void
    {
        if ($cert->remote_id === null) {
            return;
        }
        $this->own($cert, 'certificate');
        $this->ignore404(fn () => $this->http->write('DELETE', '/open/user/certificates/'.$cert->remote_id));
    }

    public function bindCert(CdnResource $server, CdnResource $cert): void
    {
        $this->own($cert, 'certificate');
        $this->editCerts($server, $cert->remote_id, true);
    }

    public function unbindCert(CdnResource $server, CdnResource $cert): void
    {
        if ($cert->remote_id === null) {
            return;
        }
        $this->own($cert, 'certificate');
        $this->editCerts($server, $cert->remote_id, false);
    }

    /**
     * certificate_ids 是整体替换：每次都重新读、只加 / 减自己这一张、写完再读一遍核对；409 或核对不上就重来（最多 3 轮）。
     */
    private function editCerts(CdnResource $server, string $certId, bool $add): void
    {
        $this->own($server, 'server');
        $path = '/open/user/servers/'.$server->remote_id.'/https';
        for ($i = 0; ; $i++) {
            $cur = $this->httpsConfig($path);
            $has = in_array($certId, $cur['certificate_ids'], true);
            if ($has === $add && (! $add || $cur['enabled'])) {
                return;
            }
            if ($i >= 3) {
                throw new CdnError('CDN_NOT_APPLIED', '证书绑定写进去后没有生效', true);
            }
            $ids = $add ? array_values(array_unique([...$cur['certificate_ids'], $certId])) : array_values(array_diff($cur['certificate_ids'], [$certId]));
            $on = $ids !== [];
            try {
                $this->http->write('PUT', $path, ['enabled' => $on, 'ports' => $on ? ($cur['ports'] ?: [443]) : [], 'certificate_ids' => $ids]);
            } catch (CdnError $e) {
                if ($e->errorCode !== 'CDN_CONFLICT') {
                    throw $e;
                }
            }
        }
    }

    /** @return array{enabled: bool, ports: list<int>, certificate_ids: list<string>} */
    private function httpsConfig(string $path): array
    {
        $d = $this->http->get($path)['data'];
        // 读不懂就不能写：整体替换会把别家的证书冲掉
        if (! is_array($d) || ! array_key_exists('certificate_ids', $d) || ! (is_array($d['certificate_ids']) || $d['certificate_ids'] === null)
            || array_filter((array) $d['certificate_ids'], static fn ($x): bool => ! is_string($x) && ! is_int($x)) !== []) {
            throw new CdnError('CDN_SCHEMA', '读不懂 CDN 的 HTTPS 配置，不敢覆盖', true);
        }

        return ['enabled' => ($d['enabled'] ?? false) === true, 'ports' => array_values(array_map('intval', (array) ($d['ports'] ?? []))),
            'certificate_ids' => array_values(array_map('strval', $d['certificate_ids'] ?? []))];
    }

    public function setRedirect(CdnResource $server, bool $https): void
    {
        $this->own($server, 'server');
        $path = '/open/user/servers/'.$server->remote_id.'/http';
        $d = $this->http->get($path)['data'];
        $d = is_array($d) ? $d : [];
        if (($d['enabled'] ?? null) === true && ($d['redirect_https'] ?? null) === $https) {
            return;
        }
        $this->http->write('PUT', $path, ['enabled' => true, 'ports' => array_values(array_map('intval', (array) ($d['ports'] ?? []))) ?: [80], 'redirect_https' => $https]);
    }

    // ------------------------------------------------------------------ 请求头 / 安全 / 缓存

    public function setRequestHeader(CdnResource $server, CdnResource $header, string $name, string $value, array $domains = []): void
    {
        $this->own($server, 'server');
        $this->own($header, 'header', false);
        $base = '/open/user/servers/'.$server->remote_id.'/headers';
        $body = ['type' => 'request', 'action' => 'set', 'name' => $name, 'value' => $value, 'is_on' => true, 'order' => 0,
            'domains' => array_values($domains), 'methods' => [], 'status_list' => [], 'replace_values' => []];
        $row = $this->findHeader($base, $name, $domains, $header->remote_id);
        if ($row === null) {
            $r = $this->http->write('POST', $base, $body);
            $id = is_array($r['data']) ? self::str($r['data'], ['id']) : '';
            if ($id === '') {
                $row = $this->findHeader($base, $name, $domains, null);
                $id = $row !== null ? self::str($row, ['id']) : '';
            }
            if ($id === '') {
                throw new CdnError('CDN_SCHEMA', '请求头已提交，但在 CDN 上还查不到', true);
            }
        } else {
            $id = CdnPaths::id(self::str($row, ['id']));
            $this->http->write('PUT', $base.'/'.$id, $body);
        }
        $header->update(['remote_id' => CdnPaths::id($id), 'server_remote_id' => $server->remote_id, 'status' => 'ready']);
    }

    /** @param  list<string>  $domains */
    private function findHeader(string $base, string $name, array $domains, ?string $id): ?array
    {
        $byName = null;
        foreach (self::rows($this->http->get($base, ['type' => 'request'])['data']) as $r) {
            if ($id !== null && self::str($r, ['id']) === $id) {
                return $r;
            }
            if (strcasecmp((string) ($r['name'] ?? ''), $name) === 0 && ($r['type'] ?? 'request') === 'request' && array_values((array) ($r['domains'] ?? [])) === array_values($domains)) {
                $byName ??= $r;
            }
        }

        return $byName;
    }

    public function removeRequestHeader(CdnResource $server, CdnResource $header): void
    {
        $this->own($server, 'server');
        $this->own($header, 'header', false);
        if ($header->remote_id === null) {
            return;
        }
        $this->ignore404(fn () => $this->http->write('DELETE', '/open/user/servers/'.$server->remote_id.'/headers/'.$header->remote_id));
    }

    public function setSecurity(CdnResource $server, array $settings): array
    {
        $this->own($server, 'server');
        $skipped = [];
        $try = function (string $what, \Closure $fn) use (&$skipped): void {
            try {
                $fn();
            } catch (CdnError $e) {
                if (! in_array($e->errorCode, ['CDN_FORBIDDEN', 'CDN_REJECTED', 'CDN_NOT_FOUND'], true)) {
                    throw $e;
                }
                $skipped[] = $what;
            }
        };
        if (! empty($settings['cc_enabled'])) {
            $try('cc', fn () => $this->http->write('PUT', '/open/user/servers/'.$server->remote_id.'/cc-protection', ['enabled' => true]));
        }
        if (($settings['waf_template_id'] ?? '') !== '') {
            $try('waf', fn () => $this->http->write('POST', '/open/user/servers/'.$server->remote_id.'/waf/apply-template', ['template_id' => (string) $settings['waf_template_id'], 'enabled' => true]));
        }

        return $skipped;
    }

    public function setCache(CdnResource $server, int $htmlTtl, int $assetTtl): void
    {
        $this->own($server, 'server');
        $rule = static fn (string $prefix, int $ttl, bool $cache): array => ['condition_type' => 'url-prefix', 'condition_value' => $prefix, 'is_cache' => $cache, 'ttl' => $ttl, 'methods' => ['GET', 'HEAD'], 'status_codes' => [200]];
        // 页面短缓存、素材（文件名带哈希 / 带 ?v=）长一点：发布不需要刷新，不消耗共用的刷新额度
        $this->http->write('PUT', '/open/user/servers/'.$server->remote_id.'/config/cache', [
            'enabled' => true, 'default_ttl' => $htmlTtl, 'enable_if_modified_since' => true, 'enable_if_none_match' => true, 'skip_set_cookie' => true,
            'rules' => [
                $rule('/site-api/', 0, false), $rule('/.well-known/', 0, false),
                $rule('/_assets/', $assetTtl, true), $rule('/_media/', $assetTtl, true), $rule('/site-library/', $assetTtl, true),
                $rule('/', $htmlTtl, true),
            ],
        ]);
    }

    // ------------------------------------------------------------------ 出口 IP / 刷新 / 流量 / 过白

    public function egressIps(CdnResource $server): array
    {
        $this->own($server, 'server');
        $out = [];
        $walk = function (mixed $v, int $depth) use (&$walk, &$out): void {
            if (is_array($v) && $depth < 8) {
                foreach ($v as $x) {
                    $walk($x, $depth + 1);
                }
            } elseif (is_string($v)) {
                $n = EgressList::clean($v);
                if ($n !== null) {
                    $out[$n] = true;
                }
            }
        };
        $walk($this->http->get('/open/user/servers/'.$server->remote_id.'/origin-egress')['data'], 0);

        return array_map('strval', array_keys($out));
    }

    public function purge(CdnResource $server, string $url): void
    {
        $this->own($server, 'server');
        $this->http->write('POST', '/open/user/servers/'.$server->remote_id.'/cache/purge', ['type' => 'purge', 'key_type' => 'prefix', 'url' => $url]);
    }

    public function hostTraffic(CdnResource $server, string $day): array
    {
        $this->own($server, 'server');
        $rows = self::rows($this->http->get('/open/user/logs/access/ranking', ['server_id' => $server->remote_id, 'dimension' => 'host', 'sort' => 'bytes', 'limit' => 100, 'start_date' => $day, 'end_date' => $day])['data']);

        return array_values(array_filter(array_map(static fn (array $r): array => ['host' => strtolower(rtrim(self::str($r, ['value']), '.')), 'bytes' => max(0, (int) ($r['bytes'] ?? 0)), 'requests' => max(0, (int) ($r['requests'] ?? 0))], $rows),
            static fn (array $r): bool => $r['host'] !== ''));
    }

    /** CDN 按主域名登记（domain_mode=root），我们提交的完整域名在 source_domains_json 里：两边都认 */
    public function whitelistFind(string $domain): ?array
    {
        $zone = PublicSuffix::split($domain)['zone'] ?? $domain;
        $hit = [];
        foreach (self::rows($this->http->get('/open/user/domain-whitelist/requests', ['page' => 1, 'page_size' => 50, 'keyword' => $zone])['data']) as $r) {
            $src = $r['source_domains_json'] ?? $r['source_domains'] ?? [];
            $src = is_string($src) ? json_decode($src, true) : $src;
            $names = array_map('strtolower', array_filter([...array_values((array) ($r['domains'] ?? [])), ...array_values((array) $src), $r['domain'] ?? null], 'is_string'));
            if (in_array($domain, $names, true) || (self::str($r, ['domain_mode']) === 'root' && in_array($zone, $names, true))) {
                $why = self::str($r, ['review_note', 'last_error']);
                $st = strtolower(self::str($r, ['status'])) ?: 'submitted';
                $hit[] = ['rank' => SiteDomain::whitelistRejected($st) ? 0 : (SiteDomain::whitelistWaiting($st) ? 1 : 2), 'status' => mb_substr($st, 0, 32),
                    'text' => (self::str($r, ['zone_name', 'zone_key']) ?: '机房').' '.$st.($why !== '' ? '：'.mb_substr(Redact::text($why), 0, 120) : '')];
            }
        }
        usort($hit, static fn (array $a, array $b): int => $a['rank'] <=> $b['rank']);

        return $hit === [] ? null : ['status' => $hit[0]['status'], 'text' => mb_substr(implode('；', array_column($hit, 'text')), 0, 400)];
    }

    public function whitelistSubmit(CdnResource $server, string $domain): void
    {
        $this->own($server, 'server');
        $this->http->write('POST', '/open/user/domain-whitelist/requests', ['server_id' => $server->remote_id, 'domains' => [$domain]]);
    }

    // ------------------------------------------------------------------ 小工具

    /** 只操作登记过的：行必须在库里、属于本驱动、种类对、（要求时）有 remote_id */
    private function own(CdnResource $r, string $kind, bool $needRemote = true): void
    {
        if (! $r->exists || $r->driver !== $this->name() || $r->kind !== $kind || ($needRemote && ($r->remote_id ?? '') === '')) {
            throw new CdnError('CDN_NOT_REGISTERED', '不是本系统登记过的 CDN 资源，拒绝操作');
        }
        if ($r->remote_id !== null) {
            CdnPaths::id($r->remote_id);
        }
    }

    private function ignore404(\Closure $fn): void
    {
        try {
            $fn();
        } catch (CdnError $e) {
            if ($e->errorCode !== 'CDN_NOT_FOUND') {
                throw $e;
            }
        }
    }

    /** 列表有三种形状：data 数组、data.list、data.<名字> 数组；都不是就报错，不当成空列表（空列表会导致重复创建） */
    private static function rawRows(mixed $data): array
    {
        if ($data === null) {
            return [];
        }
        if (is_array($data)) {
            if (array_is_list($data)) {
                return $data;
            }
            foreach (['list', 'items', 'domains', 'headers', 'clusters', 'packages', 'templates', 'requests', 'rows'] as $k) {
                if (array_key_exists($k, $data) && ($data[$k] === null || (is_array($data[$k]) && array_is_list($data[$k])))) {
                    return $data[$k] ?? [];
                }
            }
        }
        throw new CdnError('CDN_SCHEMA', 'CDN 返回的列表格式看不懂', true);
    }

    /** @return list<array> */
    private static function rows(mixed $data): array
    {
        return array_values(array_filter(self::rawRows($data), 'is_array'));
    }

    /** @param  list<string>  $keys */
    private static function str(array $r, array $keys): string
    {
        foreach ($keys as $k) {
            if (isset($r[$k]) && (is_string($r[$k]) || is_int($r[$k])) && (string) $r[$k] !== '') {
                return (string) $r[$k];
            }
        }

        return '';
    }

    private static function time(string $v): ?CarbonImmutable
    {
        if ($v === '' || str_starts_with($v, '0001-')) {
            return null;
        }
        try {
            return ctype_digit($v) ? CarbonImmutable::createFromTimestamp((int) $v) : CarbonImmutable::parse($v);
        } catch (Throwable) {
            return null;
        }
    }
}
