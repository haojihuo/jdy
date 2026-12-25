<?php

namespace App\SiteDomain\Services;

use App\Site\Content\PlatformClient;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use App\Site\Support\SiteException;
use App\SiteDomain\Cdn\Cdn007Client;
use App\SiteDomain\Cdn\Cdn007Driver;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnManager;
use App\SiteDomain\Cdn\EgressList;
use App\SiteDomain\Models\DomainEvent;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Support\DomainName;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** 平台的 CDN 设置（site_cdn_settings 单行）。密钥只写不读：对外只有「已填写」和 ID 末 4 位。 */
class CdnSettings
{
    private const DEFAULTS = [
        'region' => 'mainland', 'cluster_id' => '', 'billing_method' => 'package', 'billing_source_id' => '', 'site_mode' => 'shared',
        'origin' => ['scheme' => 'https', 'host' => '', 'port' => 51101, 'host_header' => ''], 'host_mode' => 'host', 'require_icp_review' => true,
        'plan_limits' => ['default' => 1, 'plans' => []], 'extra_blocked_domains' => [],
        'security' => ['cc_enabled' => true, 'waf_template_id' => ''], 'cache' => ['html_ttl' => 60, 'asset_ttl' => 3600],
        'traffic' => ['quota_gb' => 100, 'cycle_start' => null], 'le_email' => '', 'extra_egress_ips' => [],
        'official_company' => null, 'reserved_domains' => null,   // reserved_domains：null = 用默认的一份
    ];

    public function __construct(private readonly PlatformClient $platform) {}

    public function row(): object
    {
        $r = DB::table('site_cdn_settings')->where('id', 1)->first();
        if ($r === null) {
            DB::table('site_cdn_settings')->insertOrIgnore(['id' => 1, 'enabled' => false, 'driver' => 'fake', 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
            $r = DB::table('site_cdn_settings')->where('id', 1)->first();
        }

        return $r;
    }

    public static function switchOn(): bool
    {
        return (bool) config('site_domain.enabled', false);
    }

    public function enabled(): bool
    {
        return self::switchOn() && (bool) $this->row()->enabled;
    }

    public function driver(): string
    {
        return (string) $this->row()->driver;
    }

    public function simulated(): bool
    {
        return $this->driver() === 'fake';
    }

    /** @return array<string, mixed> 除密钥外的设置（带默认值） */
    public function data(): array
    {
        return self::merge((array) json_decode((string) $this->row()->data, true));
    }

    private static function merge(array $d): array
    {
        $out = self::DEFAULTS;
        foreach ($d as $k => $v) {
            if (array_key_exists($k, $out)) {
                $out[$k] = is_array($out[$k]) && is_array($v) && ! array_is_list($out[$k]) ? array_merge($out[$k], $v) : $v;
            }
        }

        return $out;
    }

    public function reviewRequired(): bool
    {
        $d = $this->data();

        return $d['region'] === 'mainland' || (bool) $d['require_icp_review'];
    }

    /** @return array{0: string, 1: string} */
    public function credentials(): array
    {
        $id = (string) config('site_domain.access_key_id', '');
        $secret = (string) config('site_domain.access_key_secret', '');
        if ($id !== '' && $secret !== '') {
            return [$id, $secret];
        }
        $r = $this->row();

        return [self::dec($r->access_key_id_enc), self::dec($r->access_key_secret_enc)];
    }

    private static function dec(?string $v): string
    {
        if ($v === null || $v === '') {
            return '';
        }
        try {
            return Crypt::decryptString($v);
        } catch (Throwable) {
            Log::error('site.cdn.credentials_unreadable');   // APP_KEY 换过：当作没填

            return '';
        }
    }

    private static function envOverride(): bool
    {
        return (string) config('site_domain.access_key_id', '') !== '' && (string) config('site_domain.access_key_secret', '') !== '';
    }

    /** @return list<string> 还缺什么（空 = 可以开始建） */
    public function missing(): array
    {
        $d = $this->data();
        if ($this->simulated()) {
            return [];
        }
        $m = [];
        [$id, $secret] = $this->credentials();
        if ($id === '' || $secret === '') {
            $m[] = 'credentials';
        }
        foreach (['cluster_id', 'billing_source_id'] as $k) {
            if ($d[$k] === '') {
                $m[] = $k;
            }
        }
        if ($d['origin']['host'] === '') {
            $m[] = 'origin.host';
        }

        return $m;
    }

    /** @return list<string> 平台域名：本身和子域都不能绑 */
    public function platformDomains(): array
    {
        $d = $this->data();
        $host = (string) parse_url((string) config('site.public_base', ''), PHP_URL_HOST);

        return array_values(array_unique(array_filter(array_merge((array) config('site_domain.platform_domains', []), $d['extra_blocked_domains'],
            [$host, (string) config('site.base_domain', ''), $d['origin']['host'], $d['origin']['host_header']]), static fn ($x): bool => is_string($x) && $x !== '' && filter_var($x, FILTER_VALIDATE_IP) === false)));
    }

    public static function zone(): string
    {
        return (string) config('site_domain.platform_zone');
    }

    /**
     * 谁都不能绑的（本身和子域）：写死的一份 + platformDomains() 里除平台主域名自己以外的全部（主站、回源地址、补充清单）。
     *
     * @return list<string>
     */
    public function platformFixed(): array
    {
        $norm = static fn ($x): string => strtolower(trim((string) $x, " .\t"));

        return array_values(array_unique(array_filter(array_map($norm, array_merge((array) config('site_domain.platform_in_use', []), $this->platformDomains())),
            static fn (string $x): bool => $x !== '' && $x !== self::zone())));
    }

    /** @return list<string> 平台页上能增减的保留名单（完整域名） */
    public function reserved(): array
    {
        return $this->data()['reserved_domains'] ?? array_map(static fn (string $x): string => $x.'.'.self::zone(), (array) config('site_domain.platform_reserved', []));
    }

    public function officialCompany(): int
    {
        return (int) ($this->data()['official_company']['id'] ?? 0);
    }

    /** 平台域名能不能给这家企业绑：null = 可以；否则是 DomainName 的拒绝原因 */
    public function platformProblem(string $ascii, int $company): ?string
    {
        return match (true) {
            DomainName::under($ascii, $this->platformFixed()), DomainName::under($ascii, $this->reserved()) => 'platform_in_use',
            DomainName::under($ascii, [self::zone()]) && ($company <= 0 || $company !== $this->officialCompany()) => 'platform_official',
            default => null,
        };
    }

    public function limitFor(string $plan, int $company = 0): int
    {
        $l = $this->data()['plan_limits'];
        $n = max(0, (int) ($l['plans'][$plan] ?? $l['default'] ?? 1));
        foreach ((array) config('site_domain.company_limits', []) as $row) {
            if (preg_match('/^([1-9]\d{0,18})\s*:\s*(\d{1,2})$/D', (string) $row, $m) === 1 && (int) $m[1] === $company) {
                $n = max($n, (int) $m[2]);
            }
        }

        return $n;
    }

    // ------------------------------------------------------------------ 系统自己记的

    public function runtime(string $key, mixed $default = null): mixed
    {
        return ((array) json_decode((string) $this->row()->runtime, true))[$key] ?? $default;
    }

    /** 读—改—写在一个事务里，免得定时任务和平台页互相覆盖 */
    public function putRuntime(string $key, mixed $value): void
    {
        $this->row();
        DB::transaction(function () use ($key, $value): void {
            $r = DB::table('site_cdn_settings')->where('id', 1)->lockForUpdate()->first();
            $rt = (array) json_decode((string) $r->runtime, true);
            $rt[$key] = $value instanceof \Closure ? $value($rt[$key] ?? null) : $value;
            DB::table('site_cdn_settings')->where('id', 1)->update(['runtime' => json_encode($rt, JSON_UNESCAPED_UNICODE)]);
        });
    }

    /** 校验方式：header_ip（密钥请求头 + IP 名单）/ ip_only（套餐不支持请求头） */
    public function authMode(string $driver): string
    {
        return (string) ($this->runtime('origin_auth', [])[$driver]['mode'] ?? 'header_ip');
    }

    // ------------------------------------------------------------------ 平台页

    public function view(): array
    {
        $r = $this->row();
        $d = $this->data();
        [$id, $secret] = $this->credentials();
        $env = self::envOverride();
        $auth = (array) ($this->runtime('origin_auth', [])[$r->driver] ?? []);
        $mode = (string) ($auth['mode'] ?? 'header_ip');
        $days = $r->key_expires_on !== null && ! $env ? (int) now()->startOfDay()->diffInDays(CarbonImmutable::parse($r->key_expires_on)->startOfDay(), false) : null;

        return [
            'switch' => self::switchOn(), 'enabled' => (bool) $r->enabled, 'driver' => $r->driver,
            'driver_options' => array_map(static fn (string $v, string $l): array => ['value' => $v, 'label' => $l], array_keys(CdnManager::DRIVERS), CdnManager::DRIVERS),
            'simulated' => $r->driver === 'fake', 'revision' => (int) $r->revision, 'api_host' => Cdn007Client::HOSTS[0],
            'credentials' => ['filled' => $id !== '' && $secret !== '', 'source' => $env ? 'env' : 'db', 'access_key_id_tail' => strlen($id) >= 8 ? substr($id, -4) : null,
                'secret_filled' => $secret !== '', 'expires_on' => $env || $r->key_expires_on === null ? null : substr((string) $r->key_expires_on, 0, 10), 'days_left' => $days, 'env_override' => $env],
            'source_ip_hint' => self::sourceIp(),
            'key_advice' => ['权限只勾 read 和 resources:write', '不要勾下单、支付、退款权限', '密钥默认 90 天过期，到期前请换新（系统会在剩 30 天、7 天时提醒）'],
        ] + ['reserved_domains' => $this->reserved()] + $d + [
            'icp_review_locked' => $d['region'] === 'mainland',
            'platform_zone' => self::zone(), 'reserved_fixed' => array_values(array_filter($this->platformFixed(), static fn (string $x): bool => DomainName::under($x, [self::zone()]))),
            'origin_auth' => ['mode' => $mode, 'text' => $mode === 'ip_only' ? '只靠回源 IP 名单' : '密钥请求头 + 回源 IP 名单',
                'header_supported' => $auth['header_supported'] ?? null, 'warning' => $auth['warning'] ?? null],
            'ready' => $this->missing() === [], 'missing' => $this->missing(),
            'updated_at' => $r->updated_at !== null ? CarbonImmutable::parse($r->updated_at)->toIso8601String() : null, 'updated_by' => $r->updated_by !== null ? (int) $r->updated_by : null,
        ];
    }

    /** 填到 007CDN「允许调用的来源 IP」里的地址：本服务器访问外网用的那个 */
    private static function sourceIp(): array
    {
        $ips = array_values(array_filter((array) config('site_domain.egress_ips', []), static fn ($x): bool => filter_var($x, FILTER_VALIDATE_IP) !== false));
        $source = 'config';
        if ($ips === []) {
            $source = 'detected';
            // UDP connect 不发包，只让系统选出口地址
            $f = @stream_socket_client('udp://223.5.5.5:53', $e, $m, 1);
            $n = $f !== false ? (string) stream_socket_get_name($f, false) : '';
            $f !== false && fclose($f);
            $ip = substr($n, 0, (int) strrpos($n, ':'));
            $ips = filter_var($ip, FILTER_VALIDATE_IP) !== false ? [$ip] : [];
        }
        $private = $ips === [] || filter_var($ips[0], FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;

        return ['ips' => $ips, 'source' => $source, 'private' => $private, 'text' => $private
            ? '探测到的是内网地址，请向运维确认本服务器访问外网的公网 IP，再填到 007CDN 的「允许调用的来源 IP」'
            : '在 007CDN 创建密钥时，「允许调用的来源 IP」填上面的地址'];
    }

    public function update(array $in, SiteActor $actor): array
    {
        $err = [];
        $bad = static function (string $p, string $m) use (&$err): void {
            $err[] = ['path' => $p, 'message' => $m];
        };
        $cur = $this->row();
        $d = $this->data();
        $set = [];
        foreach (['enabled', 'require_icp_review', 'clear_credentials', 'confirm_driver_switch'] as $k) {
            if (array_key_exists($k, $in) && ! is_bool($in[$k])) {
                $bad($k, '要传 true 或 false');
            }
        }
        if (array_key_exists('driver', $in) && ! (is_string($in['driver']) && isset(CdnManager::DRIVERS[$in['driver']]))) {
            $bad('driver', '没有这个驱动');
        }
        $enum = ['region' => ['mainland', 'overseas'], 'billing_method' => array_keys(Cdn007Driver::BILLING), 'site_mode' => ['shared', 'per_company'], 'host_mode' => ['host', 'header']];
        foreach ($enum as $k => $opts) {
            if (array_key_exists($k, $in)) {
                in_array($in[$k], $opts, true) ? $d[$k] = $in[$k] : $bad($k, '只能是 '.implode(' / ', $opts));
            }
        }
        foreach (['cluster_id', 'billing_source_id'] as $k) {
            if (array_key_exists($k, $in)) {
                is_string($in[$k]) && preg_match('/^[A-Za-z0-9_-]{0,64}$/D', $in[$k]) === 1 ? $d[$k] = $in[$k] : $bad($k, '格式不对，请从下拉里选');
            }
        }
        if (array_key_exists('origin', $in)) {
            $o = array_merge($d['origin'], is_array($in['origin']) ? array_intersect_key($in['origin'], self::DEFAULTS['origin']) : ['host' => false]);
            $h = is_string($o['host']) ? strtolower(trim($o['host'])) : null;
            $main = strtolower((string) parse_url((string) config('site.public_base', ''), PHP_URL_HOST));
            if (! in_array($o['scheme'], ['http', 'https'], true)) {
                $bad('origin.scheme', '只能是 http / https');
            }
            if (! is_int($o['port']) || $o['port'] < 1 || $o['port'] > 65535) {
                $bad('origin.port', '端口要是 1–65535');
            }
            if ($h === null || ($h !== '' && filter_var($h, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                && preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*$/D', $h) !== 1)) {
                $bad('origin.host', '请填官网机的公网 IP 或域名');
            } elseif ($h !== '' && $h === $main) {
                $bad('origin.host', '不能填主站地址，官网流量要走单独的官网机');
            }
            $hh = is_string($o['host_header']) ? strtolower(trim($o['host_header'])) : null;
            if ($hh === null || ($hh !== '' && preg_match('/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]*$/D', $hh) !== 1)) {
                $bad('origin.host_header', '回源 Host 要是一个域名，或留空');
            }
            $d['origin'] = ['scheme' => $o['scheme'], 'host' => (string) $h, 'port' => $o['port'], 'host_header' => (string) $hh];
        }
        if ($d['host_mode'] === 'header') {
            if (! config('site_domain.allow_header_host', false)) {
                $bad('host_mode', '固定回源 Host 的方式还没用真实密钥验证过，暂时不能选');
            } elseif ($d['origin']['host_header'] === '') {
                $bad('origin.host_header', '这种方式要填我们自己已备案的域名');
            }
        } elseif ($d['origin']['host_header'] !== '') {
            $bad('origin.host_header', '多个客户域名共用一个 CDN 网站，回源要保留访客的域名，这里必须留空');
        }
        if (array_key_exists('require_icp_review', $in) && is_bool($in['require_icp_review'])) {
            $d['require_icp_review'] = $in['require_icp_review'];
        }
        if ($d['region'] === 'mainland') {
            if (($in['require_icp_review'] ?? true) === false) {
                $bad('require_icp_review', '大陆集群必须人工确认备案后才能开通，不能关闭');
            }
            $d['require_icp_review'] = true;
        }
        if (array_key_exists('plan_limits', $in)) {
            $p = is_array($in['plan_limits']) ? $in['plan_limits'] : [];
            $okN = static fn ($n): bool => is_int($n) && $n >= 0 && $n <= 100;
            $plans = $p['plans'] ?? $d['plan_limits']['plans'];
            if (! $okN($p['default'] ?? $d['plan_limits']['default']) || ! is_array($plans) || count($plans) > 50
                || array_filter($plans, static fn ($n, $k): bool => ! $okN($n) || preg_match('/^[A-Za-z0-9_-]{1,32}$/D', (string) $k) !== 1, ARRAY_FILTER_USE_BOTH) !== []) {
                $bad('plan_limits', '每个套餐的域名数要是 0–100 的整数');
            } else {
                $d['plan_limits'] = ['default' => $p['default'] ?? $d['plan_limits']['default'], 'plans' => $plans];
            }
        }
        if (array_key_exists('extra_blocked_domains', $in)) {
            $l = is_array($in['extra_blocked_domains']) ? array_values(array_unique(array_map(static fn ($x) => is_string($x) ? strtolower(trim($x, " .\t")) : false, $in['extra_blocked_domains']))) : [false];
            count($l) <= 200 && array_filter($l, static fn ($x): bool => ! is_string($x) || preg_match('/^(?=.{3,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,}$/D', $x) !== 1) === []
                ? $d['extra_blocked_domains'] = $l : $bad('extra_blocked_domains', '每项要是一个域名（最多 200 个）');
        }
        if (array_key_exists('reserved_domains', $in)) {
            $d['reserved_domains'] = $this->cleanReserved($in['reserved_domains'], $bad) ?? $d['reserved_domains'];
        }
        $note = null;
        if (array_key_exists('official_company', $in)) {
            [$d['official_company'], $note] = $this->cleanOfficial($in['official_company'], $d['official_company'], $bad);
        }
        if (array_key_exists('extra_egress_ips', $in)) {
            $l = is_array($in['extra_egress_ips']) ? array_map(static fn ($x) => is_string($x) ? EgressList::clean($x) : null, $in['extra_egress_ips']) : [null];
            count($l) <= 200 && ! in_array(null, $l, true) ? $d['extra_egress_ips'] = array_values(array_unique($l)) : $bad('extra_egress_ips', '每项要是公网 IP，或不大于 /24（IPv6 /48）的网段');
        }
        if (array_key_exists('security', $in)) {
            $s = array_merge($d['security'], is_array($in['security']) ? array_intersect_key($in['security'], self::DEFAULTS['security']) : ['cc_enabled' => null]);
            is_bool($s['cc_enabled']) && is_string($s['waf_template_id']) && preg_match('/^[A-Za-z0-9_-]{0,64}$/D', $s['waf_template_id']) === 1 ? $d['security'] = $s : $bad('security', '格式不对');
        }
        if (array_key_exists('cache', $in)) {
            $c = array_merge($d['cache'], is_array($in['cache']) ? array_intersect_key($in['cache'], self::DEFAULTS['cache']) : ['html_ttl' => null]);
            is_int($c['html_ttl']) && $c['html_ttl'] >= 10 && $c['html_ttl'] <= 3600 && is_int($c['asset_ttl']) && $c['asset_ttl'] >= 60 && $c['asset_ttl'] <= 2592000
                ? $d['cache'] = $c : $bad('cache', '页面缓存 10–3600 秒，素材缓存 60 秒–30 天');
        }
        if (array_key_exists('traffic', $in)) {
            $t = array_merge($d['traffic'], is_array($in['traffic']) ? array_intersect_key($in['traffic'], self::DEFAULTS['traffic']) : ['quota_gb' => null]);
            is_int($t['quota_gb']) && $t['quota_gb'] >= 1 && $t['quota_gb'] <= 1000000 && ($t['cycle_start'] === null || self::date($t['cycle_start']) !== null)
                ? $d['traffic'] = $t : $bad('traffic', '流量额度要是正整数（GB），周期开始日写成 2026-12-23');
        }
        if (array_key_exists('le_email', $in)) {
            is_string($in['le_email']) && ($in['le_email'] === '' || (strlen($in['le_email']) <= 200 && filter_var($in['le_email'], FILTER_VALIDATE_EMAIL) !== false)) ? $d['le_email'] = $in['le_email'] : $bad('le_email', '邮箱格式不对');
        }
        // 密钥：空串 / 不传 = 不改
        $keys = [];
        foreach (['access_key_id' => '/^[\x21-\x7E]{4,256}$/D', 'access_key_secret' => '/^[\x21-\x7E]{4,512}$/D'] as $k => $re) {
            $v = $in[$k] ?? '';
            if ($v === '' || $v === null) {
                continue;
            }
            is_string($v) && preg_match($re, trim($v)) === 1 ? $keys[$k] = trim($v) : $bad($k, '格式不对，请完整复制（不含空格）');
        }
        if ($keys !== [] && self::envOverride()) {
            $bad('access_key_id', '密钥已由服务器环境变量指定，不能在这里改');
        }
        if (array_key_exists('key_expires_on', $in) && $in['key_expires_on'] !== null && self::date($in['key_expires_on']) === null) {
            $bad('key_expires_on', '日期写成 2027-03-23');
        }
        if ($err !== []) {
            throw new SiteException(422, 'CDN_SETTINGS_INVALID', $err[0]['message'], ['errors' => $err]);
        }
        if (array_key_exists('reserved_domains', $in) || array_key_exists('official_company', $in)) {
            $this->checkBound($d);
        }
        $newDriver = $in['driver'] ?? $cur->driver;
        if ($newDriver === 'cdn007') {
            $this->checkBilling($in, $d, $keys);
        }
        if (! empty($in['clear_credentials'])) {
            $set += ['access_key_id_enc' => null, 'access_key_secret_enc' => null, 'key_expires_on' => null];
            $keys = [];
        }
        if ($keys !== []) {
            isset($keys['access_key_id']) && $set['access_key_id_enc'] = Crypt::encryptString($keys['access_key_id']);
            isset($keys['access_key_secret']) && $set['access_key_secret_enc'] = Crypt::encryptString($keys['access_key_secret']);
            $set['key_expires_on'] = now()->addDays(90)->toDateString();
        }
        if (! empty($in['key_expires_on'])) {
            $set['key_expires_on'] = $in['key_expires_on'];
        }
        if (array_key_exists('enabled', $in)) {
            $set['enabled'] = $in['enabled'];
        }
        // 正式环境没接真实 CDN 时不能对客户开放：不然客户会照着模拟状态去改自己的解析
        if ((bool) ($set['enabled'] ?? $cur->enabled) && $newDriver === 'fake' && ! config('site_domain.allow_fake')) {
            throw new SiteException(422, 'CDN_SETTINGS_INVALID', '现在是模拟，不能对客户开放。请先选 007CDN、填好密钥并测试连接', ['errors' => [['path' => 'driver', 'message' => '请先选 007CDN']]]);
        }
        $d['traffic']['cycle_start'] ??= now()->toDateString();
        $reset = [];
        if ($newDriver !== $cur->driver) {
            $using = SiteDomain::query()->kept()->where('driver', $cur->driver)->pluck('id');
            if ($using->isNotEmpty()) {
                $can = $cur->driver === 'fake';
                if (! $can || empty($in['confirm_driver_switch'])) {
                    throw new SiteException(409, 'CDN_DRIVER_IN_USE', $can ? '还有 '.$using->count().' 个模拟域名；确认切换后它们会退回「等待 TXT 验证」重新开始' : '还有 '.$using->count().' 个域名在用真实 CDN，要先全部解绑才能切回模拟',
                        ['count' => $using->count(), 'can_force' => $can]);
                }
                $reset = $using->all();
            }
            $set['driver'] = $newDriver;
        }
        DB::transaction(function () use ($set, $d, $in, $cur, $actor, $reset, $newDriver): void {
            $n = DB::table('site_cdn_settings')->where('id', 1)->where('revision', is_int($in['revision'] ?? null) ? $in['revision'] : -1)
                ->update($set + ['data' => json_encode($d, JSON_UNESCAPED_UNICODE), 'revision' => $cur->revision + 1, 'updated_by' => $actor->userId, 'updated_at' => now()]);
            if ($n !== 1) {
                throw new SiteException(409, 'CDN_SETTINGS_CONFLICT', '设置已被别人改过，请刷新后再改', ['revision' => (int) $cur->revision]);
            }
            if ($reset !== []) {
                $this->resetFake($reset, $newDriver, $actor);
            }
        });
        // 只记改了哪些项，不记值（密钥）
        $changed = array_values(array_diff(array_keys($in), ['revision', 'confirm_driver_switch']));
        DomainEvent::log(null, 'settings.update', '改动项：'.implode('、', array_map(static fn ($k): string => mb_substr((string) $k, 0, 40), array_slice($changed, 0, 30))), $actor);
        SiteAudit::record($actor, 'cdn.settings', null, ['changed' => array_slice($changed, 0, 30)], 'success', 3);
        if ($note !== null) {
            DomainEvent::log(null, 'settings.official_company', $note['text'], $actor);
            SiteAudit::record($actor, 'cdn.official_company', null, ['from' => $note['from'], 'to' => $note['to']], 'success', 3);
        }
        if (array_intersect($changed, ['access_key_id', 'access_key_secret', 'key_expires_on', 'clear_credentials']) !== []) {
            $this->putRuntime('key_notice', null);
        }

        return $this->view();
    }

    /**
     * 保留名单：可以只写前面那一段（m），也可以写全（m.jdyclouds.com）。只收平台主域名下的。
     *
     * @return ?list<string> 有问题 = null
     */
    private function cleanReserved(mixed $in, \Closure $bad): ?array
    {
        if (! is_array($in) || count($in) > 200) {
            $bad('reserved_domains', '保留名单最多 200 个');

            return null;
        }
        $out = [];
        foreach ($in as $x) {
            $s = is_string($x) ? trim($x) : '';
            try {
                $n = DomainName::parse($s !== '' && preg_match('/[.。．｡]/u', $s) !== 1 ? $s.'.'.self::zone() : $s)->ascii;
            } catch (SiteException) {
                $n = '';
            }
            if ($n === '' || $n === self::zone() || ! DomainName::under($n, [self::zone()])) {
                $bad('reserved_domains', '「'.mb_substr($s, 0, 60).'」不对：要写 '.self::zone().' 前面的名字，例如 api');

                return null;
            }
            $out[] = $n;
        }

        return array_values(array_unique($out));
    }

    /**
     * 官方企业：{id, name}，name 是页面确认时给人看的那个名称，要和现在的真实名称一样；null = 不设。
     *
     * @return array{0: ?array, 1: ?array}
     */
    private function cleanOfficial(mixed $in, ?array $cur, \Closure $bad): array
    {
        $tag = static fn (?array $c): string => $c !== null ? $c['name'].'（编号 '.$c['id'].'）' : '没有设';
        $new = null;
        if ($in !== null) {
            if (! is_array($in) || ! is_int($in['id'] ?? null) || $in['id'] <= 0 || ! is_string($in['name'] ?? null)) {
                $bad('official_company', '请搜索企业名称后选一家');

                return [$cur, null];
            }
            $s = $this->platform->companySummary($in['id']);
            if ($s === null) {
                $bad('official_company', '现在核对不了这家企业，请稍后再试');

                return [$cur, null];
            }
            if ($s['name'] === '' || $s['status'] !== 'active') {
                $bad('official_company', $s['status'] === 'missing' ? '没有这家企业，请重新选' : '这家企业现在不能用（可能已停用），请重新选');

                return [$cur, null];
            }
            if ($s['name'] !== trim($in['name'])) {
                // 列表里的名称可能是旧的：把现在的名称交给页面，请人再确认一次
                throw new SiteException(409, 'OFFICIAL_COMPANY_NAME', '这家企业现在叫「'.mb_substr($s['name'], 0, 60).'」，请确认是不是它', ['name' => $s['name']]);
            }
            $new = ['id' => $in['id'], 'name' => mb_substr($s['name'], 0, 100)];
        }
        $same = ($cur['id'] ?? null) === ($new['id'] ?? null);

        return [$new, $same ? null : ['from' => $cur, 'to' => $new, 'text' => '官方企业：'.$tag($cur).' → '.$tag($new)]];
    }

    /** 已经绑着的平台主域名下的官网，不能因为改设置变成「不该绑的」：要先解绑 */
    private function checkBound(array $d): void
    {
        $reserved = $d['reserved_domains'] ?? $this->reserved();
        $official = (int) ($d['official_company']['id'] ?? 0);
        $hold = [];
        $owner = [];
        foreach (SiteDomain::query()->kept()->get(['domain', 'company_id']) as $x) {
            if (! DomainName::under($x->domain, [self::zone()])) {
                continue;
            }
            DomainName::under($x->domain, $reserved) && $hold[] = $x->domain;
            (int) $x->company_id !== $official && $owner[] = $x->domain;
        }
        if ($owner !== []) {
            throw new SiteException(409, 'OFFICIAL_COMPANY_IN_USE', '现在的官方企业还绑着 '.implode('、', array_slice($owner, 0, 5)).'，要先解绑才能换', ['domains' => $owner]);
        }
        if ($hold !== []) {
            throw new SiteException(409, 'RESERVED_IN_USE', implode('、', array_slice($hold, 0, 5)).' 正绑在官网上，要先解绑才能放进保留名单', ['domains' => $hold]);
        }
    }

    /** 选了计费来源（或带着已选的切到真实 CDN）就去 CDN 核对：必须是本账号已购的。查不到、连不上都不保存 */
    private function checkBilling(array $in, array $d, #[\SensitiveParameter] array $keys): void
    {
        $picked = array_key_exists('billing_method', $in) || array_key_exists('billing_source_id', $in);
        if (! $picked && (! array_key_exists('driver', $in) || $d['billing_source_id'] === '')) {
            return;
        }
        $bad = static fn (string $m) => throw new SiteException(422, 'CDN_SETTINGS_INVALID', $m, ['errors' => [['path' => 'billing_source_id', 'message' => $m]]]);
        if ($d['billing_source_id'] === '') {
            $bad('请选择已购的套餐或流量包');
        }
        [$id, $secret] = $this->credentials();
        try {
            (new Cdn007Driver(new Cdn007Client($keys['access_key_id'] ?? $id, $keys['access_key_secret'] ?? $secret)))->assertBilling($d['billing_method'], $d['billing_source_id']);
        } catch (CdnError $e) {
            $bad($e->errorCode === 'CDN_BILLING_INVALID' ? $e->getMessage() : '没法向 CDN 核对这个套餐，没有保存：'.$e->getMessage());
        }
    }

    /** 模拟 → 真实：模拟资源作废，域名全部重新验证（验证过、备案确认过的都不算数） */
    private function resetFake(array $ids, string $driver, SiteActor $actor): void
    {
        foreach (SiteDomain::query()->whereIn('id', $ids)->get() as $d) {
            if ($d->status === 'removing') {
                $d->update(['status' => 'removed', 'claim_key' => null, 'live_key' => null, 'is_primary' => false, 'next_run_at' => null]);

                continue;
            }
            $from = $d->status;
            $demo = DomainName::isDemo($d->domain);
            $d->update(['driver' => $driver, 'status' => $demo ? 'removed' : 'pending_txt', 'claim_key' => null, 'live_key' => $demo ? null : $d->live_key, 'prev_status' => null, 'failed_step' => null,
                'txt_verified_at' => null, 'icp_review' => $this->reviewRequired() ? 'pending' : 'not_required', 'icp_reviewed_at' => null, 'icp_reviewed_by' => null, 'icp_review_note' => null,
                'cname_target' => null, 'cname_since' => null, 'cert_status' => 'none', 'cert_requested_at' => null, 'cert_expires_at' => null, 'cert_requests' => 0, 'is_primary' => false,
                'dns_seen' => null, 'dns_fail_days' => 0, 'error_code' => null, 'error_message' => null, 'attempts' => 0, 'suspended_by' => null, 'suspend_reason' => null,
                'activated_at' => null, 'next_run_at' => $demo ? null : now(), 'created_at' => now()]);
            DomainEvent::log($d, 'driver.reset', '平台从模拟切到真实 CDN，重新验证', $actor, $from, $d->status);
        }
        DB::table('site_cdn_resources')->where('driver', 'fake')->delete();
    }

    private static function date(mixed $v): ?string
    {
        return is_string($v) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $v : null;
    }
}
