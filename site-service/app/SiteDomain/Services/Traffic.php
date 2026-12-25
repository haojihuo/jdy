<?php

namespace App\SiteDomain\Services;

use App\Site\Models\Site;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnManager;
use App\SiteDomain\Models\CdnResource;
use App\SiteDomain\Models\SiteDomain;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** 按域名的流量：每小时从 CDN 访问日志排行（dimension=host）取今天和昨天的，存自己的表（CDN 日志只留几天）。 */
class Traffic
{
    public function __construct(private readonly CdnSettings $settings, private readonly CdnManager $cdn, private readonly Notices $notices) {}

    public function collect(): void
    {
        $name = $this->settings->driver();
        $owner = SiteDomain::query()->where('driver', $name)->whereNotNull('claim_key')->pluck('company_id', 'domain');
        $ok = false;
        foreach ([now()->subDay()->toDateString(), now()->toDateString()] as $day) {
            $sum = [];
            try {
                foreach (CdnResource::query()->where(['driver' => $name, 'kind' => 'server', 'status' => 'ready'])->get() as $s) {
                    foreach ($this->cdn->driver($name)->hostTraffic($s, $day) as $r) {
                        // 不认识的 Host（扫描器乱填的）合到一行，免得把表撑大
                        $h = isset($owner[$r['host']]) ? $r['host'] : '-';
                        $sum[$h] = ['bytes' => ($sum[$h]['bytes'] ?? 0) + $r['bytes'], 'requests' => ($sum[$h]['requests'] ?? 0) + $r['requests']];
                    }
                }
            } catch (CdnError $e) {
                Log::warning('site.cdn.traffic_failed', ['code' => $e->errorCode]);

                return;
            }
            foreach ($sum as $h => $v) {
                DB::table('site_cdn_traffic')->updateOrInsert(['day' => $day, 'domain' => $h], $v + ['company_id' => $owner[$h] ?? null, 'updated_at' => now()]);
            }
            $ok = true;
        }
        if ($ok) {
            $this->settings->putRuntime('traffic_at', now()->timestamp);
            $this->alert();
        }
    }

    private function quota(): array
    {
        $t = $this->settings->data()['traffic'];
        $start = $t['cycle_start'] ?? now()->startOfMonth()->toDateString();
        $limit = (int) $t['quota_gb'] * 1073741824;
        $used = $this->settings->simulated() ? 0 : (int) DB::table('site_cdn_traffic')->where('day', '>=', $start)->sum('bytes');
        $p = $limit > 0 ? round($used * 100 / $limit, 1) : 0;

        return ['bytes' => $limit, 'used_bytes' => $used, 'percent' => $p, 'level' => $p >= 90 ? 'critical' : ($p >= 70 ? 'warn' : 'ok'), 'cycle_start' => $start, 'source' => 'sum_of_hosts'];
    }

    private function alert(): void
    {
        $q = $this->quota();
        $lv = $q['level'] === 'critical' ? 90 : ($q['level'] === 'warn' ? 70 : 0);
        $k = $q['cycle_start'].':'.$lv;
        $last = (string) $this->settings->runtime('traffic_notice', '');
        if ($lv === 0 || $last === $k || $last === $q['cycle_start'].':90') {
            return;
        }
        $this->settings->putRuntime('traffic_notice', $k);
        $this->notices->platform($this->settings->simulated(), 'traffic:'.$k, '官网 CDN 流量已用 '.$q['percent'].'%', '所有企业共用的流量额度已用 '.$q['percent'].'%（按访问日志统计，和账单会有差异），用完后官网可能打不开，请及时续费或加流量包');
    }

    public function view(int $days): array
    {
        $days = max(1, min(90, $days));
        $from = now()->subDays($days - 1)->toDateString();
        $sites = Site::query()->pluck('slug', 'company_id');
        $companies = [];
        $other = ['bytes' => 0, 'requests' => 0];
        foreach (DB::table('site_cdn_traffic')->where('day', '>=', $from)->selectRaw('domain, company_id, SUM(bytes) as b, SUM(requests) as r')->groupBy('domain', 'company_id')->get() as $r) {
            if ($r->company_id === null) {
                $other = ['bytes' => $other['bytes'] + (int) $r->b, 'requests' => $other['requests'] + (int) $r->r];

                continue;
            }
            $c = &$companies[(int) $r->company_id];
            $c ??= ['company_id' => (int) $r->company_id, 'site_name' => $sites[$r->company_id] ?? null, 'bytes' => 0, 'requests' => 0, 'domains' => []];
            $c['bytes'] += (int) $r->b;
            $c['requests'] += (int) $r->r;
            $c['domains'][] = ['domain' => $r->domain, 'bytes' => (int) $r->b, 'requests' => (int) $r->r];
            unset($c);
        }
        usort($companies, static fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);
        $at = $this->settings->runtime('traffic_at');

        return ['simulated' => $this->settings->simulated(), 'quota' => $this->quota(),
            'purge' => ['used_this_cycle' => (int) $this->settings->runtime('purge_used', 0), 'limit' => (int) config('site_domain.purge_limit', 1000)],
            'companies' => $companies, 'other' => $other,
            'days' => DB::table('site_cdn_traffic')->where('day', '>=', $from)->selectRaw('day, SUM(bytes) as b, SUM(requests) as r')->groupBy('day')->orderBy('day')->get()
                ->map(static fn ($r): array => ['day' => substr((string) $r->day, 0, 10), 'bytes' => (int) $r->b, 'requests' => (int) $r->r])->all(),
            'notes' => ['按域名流量来自 007CDN 访问日志排行（按访问域名），不是计费口径，和账单会有差异', '发布网站不消耗刷新额度：页面缓存很短，素材地址带版本号'],
            'collected_at' => $at !== null ? now()->setTimestamp((int) $at)->toIso8601String() : null];
    }
}
