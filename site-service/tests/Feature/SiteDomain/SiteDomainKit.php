<?php

namespace Tests\Feature\SiteDomain;

use App\SiteDomain\Dns\DnsClient;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Services\CdnSettings;
use App\SiteDomain\Services\Keeper;
use App\Support\Jdy2Notify;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Feature\SiteCoreSupport;

/** 自有域名测试共用：替身 DNS、替身 007CDN（真的起一个本机 HTTP 服务）、开站、推进时间 */
trait SiteDomainKit
{
    use SiteCoreSupport;

    protected string $stub = '';

    /** @var resource|null */
    protected $stubProc = null;

    protected FakeDns $dnsFake;

    /** @var list<array> */
    protected array $notes = [];

    protected array $plat = ['features' => null, 'edition' => 'JDY3', 'company' => []];

    protected function setUp(): void
    {
        parent::setUp();
        // 和线上一样用文件缓存：内存缓存把锁和普通键分开存，键名撞了测不出来
        config(['cache.default' => 'file', 'cache.stores.file.path' => $this->publishRoot.'/_cache', 'cache.stores.file.lock_path' => $this->publishRoot.'/_cache']);
        \Illuminate\Support\Facades\Cache::clearResolvedInstances();
        app('cache')->forgetDriver(['file', 'array']);
        (new \ReflectionProperty(\Illuminate\Cache\RateLimiter::class, 'cache'))->setValue(app(\Illuminate\Cache\RateLimiter::class), app('cache')->store('file'));
        $this->dnsFake = new FakeDns;
        $this->app->instance(DnsClient::class, $this->dnsFake);
        $this->notes = [];
        Jdy2Notify::$fake = function (array $b): bool {
            $this->notes[] = $b;

            return true;
        };
        config(['site_domain.enabled' => true, 'site_domain.origin_dir' => $this->publishRoot.'/_origin', 'site_domain.cdn_lock_wait' => 0, 'site_domain.egress_ips' => ['198.51.100.7'],
            'site_domain.access_key_id' => '', 'site_domain.access_key_secret' => '', 'site_domain.simulate_dns' => false, 'site_domain.allow_fake' => true, 'site_domain.box_status' => $this->publishRoot.'/_box.json', 'site_domain.platform_domains' => ['jdyclouds.com', '007cdn.cn']]);
        // 不用 fakePlatform：它的 '*' 会把发给本机替身的请求也吞掉
        Http::fake([
            'company.test/*' => function (HttpRequest $r) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);
                if (str_contains($r->url(), '/admin-perm/')) {
                    return Http::response(['permission_level' => (int) ($q['user_id'] ?? 0) >= 200 ? 'employee' : 'super_admin']);
                }
                if (str_ends_with($r->url(), '/effective-access')) {
                    return Http::response(['can_read' => true, 'is_super_admin' => true, 'data_scope' => 'manage_all', 'created_by_user_ids' => null]);
                }
                if (str_ends_with($r->url(), '/maintain-access')) {
                    return Http::response(['access' => 'edit']);
                }
                if (str_contains($r->url(), '/columns/')) {
                    return Http::response(['definition_id' => 907]);
                }
                preg_match('#/companies/(\d+)/#', $r->url(), $m);

                $cid = (int) ($m[1] ?? 0);
                if (($this->plat['company'][$cid] ?? '') === 'missing') {
                    return Http::response([], 404);
                }

                return Http::response(['id' => $cid, 'name' => $this->plat['names'][$cid] ?? '企业'.$cid, 'status' => $this->plat['company'][$cid] ?? 'active']);
            },
            'forms.test/api/v1/forms/instances/query' => fn () => Http::response(['items' => $this->rows(2), 'pagination' => ['total' => 2]]),
            'forms.test/api/v1/forms/designer/definitions*' => fn () => Http::response(['definition' => ['id' => 907], 'schema' => ['fieldSchema' => []]]),
            'forms.test/*' => function (HttpRequest $r) {
                if ($r->method() === 'POST' && str_ends_with($r->url(), '/forms/instances')) {
                    $this->formWrites[] = $r->data();
                }

                return Http::response(['mongo_instance_id' => 'm1'], 201);
            },
            'billing.test/*' => function (HttpRequest $r) {
                $f = $this->plat['features'] ?? ['f_website' => 1];
                if (str_contains($r->url(), '/entitlements/')) {
                    return Http::response(['code' => 'OK', 'data' => ['edition' => $this->plat['edition'], 'status' => 'ACTIVE', 'enforce' => true, 'exempt' => false, 'features' => $f, 'meters' => []]]);
                }

                return ($f[(string) ($r['meter'] ?? '')] ?? 1) === 1 ? Http::response(['code' => 'OK', 'data' => ['allowed' => true]])
                    : Http::response(['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '当前套餐不包含这个功能', 'data' => []], 403);
            },
            'log.test/*' => Http::response(['ok' => true]),
        ]);
    }

    protected function tearDown(): void
    {
        Jdy2Notify::$fake = null;
        if ($this->stubProc !== null) {
            proc_terminate($this->stubProc);
            proc_close($this->stubProc);
            $this->stubProc = null;
        }
        parent::tearDown();
    }

    protected function billing(array $features = ['f_website' => 1]): void
    {
        $this->plat['features'] = $features;
        config(['billing.enabled' => true, 'billing.url' => 'http://billing.test', 'billing.token' => 'tok', 'billing.cache_ttl' => 1]);
        \Illuminate\Support\Facades\Cache::flush();
    }

    /** 起替身 007CDN，并把平台设置切到 cdn007 */
    protected function startStub(array $settings = []): void
    {
        $this->stub = $this->publishRoot.'/_stub';
        mkdir($this->stub);
        for ($i = 0; $i < 10; $i++) {
            $port = random_int(20000, 45000);
            $this->stubProc = proc_open([PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/cdn-stub.php'], [1 => ['file', $this->stub.'/out', 'a'], 2 => ['file', $this->stub.'/out', 'a']], $pipes, null, ['STUB_DIR' => $this->stub, 'PATH' => getenv('PATH')]);
            for ($j = 0; $j < 100; $j++) {
                usleep(30000);
                $f = @fsockopen('127.0.0.1', $port, $e, $m, 0.2);
                if ($f !== false) {
                    fclose($f);
                    break 2;
                }
                if (! proc_get_status($this->stubProc)['running']) {
                    break;
                }
            }
        }
        config(['site_domain.cdn_test_base' => 'http://127.0.0.1:'.$port]);
        $this->settings($settings + ['enabled' => true, 'driver' => 'cdn007', 'access_key_id' => 'AKIDSTUB12345678', 'access_key_secret' => 'SECRETSTUB1234567890abcdef',
            'cluster_id' => 'clu_1', 'billing_source_id' => 'pkg_1', 'origin' => ['host' => '203.0.114.200'], 'plan_limits' => ['default' => 5]])->assertOk();
    }

    protected function settings(array $in)
    {
        $rev = app(CdnSettings::class)->view()['revision'];

        return $this->putJson('/api/v1/website-admin/cdn/settings', $in + ['revision' => $rev], $this->platformHeaders());
    }

    /** 把某家企业设成平台官方企业 */
    protected function official(?int $company = 101)
    {
        return $this->settings(['official_company' => $company === null ? null : ['id' => $company, 'name' => $this->plat['names'][$company] ?? '企业'.$company]]);
    }

    protected function admin(string $method, string $path, array $body = [])
    {
        return $this->json($method, '/api/v1/website-admin/cdn/'.$path, $body, $this->platformHeaders());
    }

    protected function addDomain(string $domain, int $company = 101, int $user = 11, array $over = [])
    {
        return $this->postJson('/api/v1/website/domains', $over + ['domain' => $domain, 'icp' => '津ICP备00000000号-1', 'icp_declared' => true], $this->gatewayHeaders($company, $user));
    }

    protected function stubState(?array $set = null): array
    {
        $f = $this->stub.'/state.json';
        $set !== null && file_put_contents($f, json_encode($set));

        return is_file($f) ? json_decode((string) file_get_contents($f), true) : ['servers' => [], 'certs' => [], 'headers' => []];
    }

    protected function stubLog(string $match = ''): array
    {
        $l = is_file($this->stub.'/log') ? array_map(static fn ($x) => json_decode($x, true), file($this->stub.'/log', FILE_IGNORE_NEW_LINES)) : [];

        return array_values(array_filter($l, static fn ($r): bool => $match === '' || preg_match('#^'.$match.'$#', $r['m'].' '.$r['p']) === 1));
    }

    protected function fault(string $match, array $f, int $times = 1): void
    {
        $p = $this->stub.'/faults.json';
        $l = is_file($p) ? json_decode((string) file_get_contents($p), true) : [];
        $l[] = ['match' => $match, 'times' => $times] + $f;
        file_put_contents($p, json_encode($l));
    }

    protected function tick(int $seconds = 61): void
    {
        $this->travel($seconds)->seconds();
        $this->stub !== '' && file_put_contents($this->stub.'/now', (string) now()->timestamp);
        app(Keeper::class)->tick();
    }

    protected function dom(int $id): SiteDomain
    {
        return SiteDomain::query()->findOrFail($id);
    }

    protected function manifest(string $f = 'manifest.json'): ?array
    {
        $p = $this->publishRoot.'/_origin/'.$f;

        return is_file($p) ? json_decode((string) file_get_contents($p), true) : null;
    }

    /** 开站 + 发布 */
    protected function liveSite(int $company = 101, int $user = 11): array
    {
        [$site, $cfg] = $this->openSite($company, $user);
        $this->saveConfig($this->richConfig($cfg), $company, $user)->assertOk();
        $this->publish($company, $user)->assertSuccessful();

        return $site;
    }

    /** 走到「已生效」 */
    protected function activate(string $domain, int $company = 101, int $user = 11): SiteDomain
    {
        $r = $this->addDomain($domain, $company, $user)->assertCreated();
        $id = $r->json('data.id');
        $this->dnsFake->set($r->json('data.records.0.host'), 'TXT', [$r->json('data.records.0.value')]);
        $this->tick();
        $this->admin('POST', "domains/$id/approve")->assertOk();
        $this->tick();
        $this->dnsFake->set($domain, 'CNAME', [(string) $this->dom($id)->cname_target]);
        $this->tick(301);
        $this->dom($id)->simulated() && $this->tick();
        $d = $this->dom($id);
        $this->assertSame('active', $d->status, $d->status.' '.$d->error_code.' '.$d->error_message);

        return $d;
    }
}
