<?php

namespace Tests\Feature\SiteDomain;

use App\Site\Support\SiteActor;
use App\SiteDomain\Cdn\CdnError;
use App\SiteDomain\Cdn\CdnManager;
use App\SiteDomain\Models\CdnResource;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Services\CdnSettings;
use App\SiteDomain\Services\DomainEngine;
use App\SiteDomain\Services\Keeper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 007CDN 驱动 + 状态机：对着本机替身 HTTP 服务真的发请求 */
class Cdn007FlowTest extends TestCase
{
    use SiteDomainKit;

    /** 到「TXT 已验证、备案已确认」，还没碰 CDN */
    private function ready(string $domain, int $company = 101, int $user = 11): int
    {
        $r = $this->addDomain($domain, $company, $user)->assertCreated();
        $this->dnsFake->set($r->json('data.records.0.host'), 'TXT', [$r->json('data.records.0.value')]);
        $this->tick();
        $this->admin('POST', 'domains/'.$r->json('data.id').'/approve')->assertOk();

        return $r->json('data.id');
    }

    private function writes(): array
    {
        return array_values(array_filter($this->stubLog(), static fn ($r): bool => $r['m'] !== 'GET' && ! str_ends_with($r['p'], '/check-dns')));
    }

    private function onlyServer(): array
    {
        $s = $this->stubState()['servers'];
        $this->assertCount(1, $s);

        return array_values($s)[0];
    }

    public function test_full_lifecycle_bind_live_renew_unbind(): void
    {
        $site = $this->liveSite();
        $this->startStub();
        $this->admin('POST', 'test')->assertOk()->assertJsonPath('data.ok', true)->assertJsonPath('data.clusters.0.id', 'clu_1')->assertJsonPath('data.packages.0.id', 'pkg_1')->assertDontSee('private-name');
        $r = $this->addDomain('www.haichuan.cn')->assertCreated();
        $id = $r->json('data.id');
        $this->tick();
        $this->tick();
        $this->assertSame([], $this->writes());   // TXT 没过：一次写请求都没有
        $this->dnsFake->set($r->json('data.records.0.host'), 'TXT', [$r->json('data.records.0.value')]);
        $this->tick();
        $this->assertSame('verified', $this->dom($id)->status);
        $this->assertStringContainsString('备案', $this->notes[0]['title']);
        $this->tick(700);
        $this->assertSame([], $this->writes());   // 备案没确认：也没有
        $this->admin('POST', "domains/$id/approve")->assertOk();
        $this->tick();
        $d = $this->dom($id);
        $this->assertSame('pending_cname', $d->status);
        $s = $this->onlyServer();
        $this->assertSame($s['cname'], $d->cname_target);
        $this->assertSame(['www.haichuan.cn'], array_column($s['domains'], 'domain'));
        $this->assertFalse($s['https']['enabled']);
        $h = array_values($this->stubState()['headers'])[0];
        $this->assertSame(['X-Jdy-Origin-Key', 'request', 'set', []], [$h['name'], $h['type'], $h['action'], $h['domains']]);
        $this->assertSame([$h['value']], $this->manifest()['sites'][0]['origin_keys']);
        $this->assertSame(['203.0.114.10', '203.0.114.11'], $this->manifest('egress.json')['ips']);   // 内网和 0.0.0.0/0 被滤掉
        $this->tick(301);
        $this->assertSame([], $this->stubLog('POST /open/user/certificates/letsencrypt'));   // CNAME 没生效不申请证书
        // CNAME 生效，证书慢慢签
        file_put_contents($this->stub.'/cert_delay.json', '200');
        $this->dnsFake->set('www.haichuan.cn', 'CNAME', [$s['cname']]);
        $this->tick();
        $this->assertSame(['cert_issuing', 'issuing'], [$this->dom($id)->status, $this->dom($id)->cert_status]);
        $this->assertFalse($this->onlyServer()['https']['enabled']);
        $this->tick();
        $this->assertSame('cert_issuing', $this->dom($id)->status);
        $this->tick(200);
        $d = $this->dom($id);
        $this->assertSame(['active', true], [$d->status, $d->is_primary]);
        $s = $this->onlyServer();
        $this->assertTrue($s['https']['enabled']);
        $this->assertSame([443], $s['https']['ports']);
        $this->assertTrue($s['http']['redirect_https']);
        $this->assertCount(1, $this->stubLog('POST /open/user/certificates/letsencrypt'));
        $this->assertCount(1, $this->stubLog('POST /open/user/servers'));
        // 主域名生效：对外地址、canonical、站点地图都换
        $html = (string) file_get_contents($this->live($site['slug']).'/about/index.html');
        $this->assertStringContainsString('<link rel="canonical" href="https://www.haichuan.cn/about/">', $html);
        $this->assertStringContainsString('<loc>https://www.haichuan.cn/about/</loc>', (string) file_get_contents($this->live($site['slug']).'/sitemap.xml'));
        $this->assertStringContainsString('Sitemap: https://www.haichuan.cn/sitemap.xml', (string) file_get_contents($this->live($site['slug']).'/robots.txt'));
        $this->getJson('/api/v1/website/site', $this->gatewayHeaders())->assertJsonPath('data.site.url', 'https://www.haichuan.cn/')->assertJsonPath('data.site.primary_domain', 'www.haichuan.cn');
        // 发布不消耗刷新额度
        $this->publish()->assertSuccessful();
        $this->assertSame([], $this->stubLog('POST .*/cache/purge'));
        $this->assertStringContainsString('https://www.haichuan.cn/about/', (string) file_get_contents($this->live($site['slug']).'/about/index.html'));
        // 续期：剩不到 30 天时提交，次日看到新到期日
        $this->travel(62)->days();
        $this->tick();
        $this->assertCount(1, $this->stubLog('POST /open/user/certificates/[^/]+/renew'));
        $this->tick(86400);
        $d = $this->dom($id);
        $this->assertSame('issued', $d->cert_status);
        $this->assertGreaterThan(80, now()->diffInDays($d->cert_expires_at));
        // 解绑：顺序固定，CDN 上清干净
        $from = count($this->stubLog());
        $this->deleteJson("/api/v1/website/domains/$id", [], $this->gatewayHeaders())->assertOk()->assertJsonPath('data.status', 'removing');
        $this->assertSame([], $this->manifest()['sites']);
        $this->tick();
        $this->assertSame('removed', $this->dom($id)->status);
        $w = array_values(array_filter(array_map(static fn ($x): string => $x['m'].' '.preg_replace('/_\d+/', '', $x['p']), array_slice($this->stubLog(), $from)), static fn ($x): bool => ! str_starts_with($x, 'GET')));
        $this->assertSame(['POST /open/user/servers/srv/cache/purge', 'POST /open/user/servers/srv/cache/purge', 'DELETE /open/user/servers/srv/domains/dom', 'PUT /open/user/servers/srv/https', 'DELETE /open/user/certificates/crt', 'DELETE /open/user/servers/srv'], $w);
        $this->assertSame([[], []], [$this->stubState()['servers'], $this->stubState()['certs']]);
        $this->assertSame(0, CdnResource::query()->count());
        $this->assertStringNotContainsString('www.haichuan.cn', (string) file_get_contents($this->live($site['slug']).'/about/index.html'));
        $this->assertFileDoesNotExist($this->live($site['slug']).'/sitemap.xml');
        // 释放后别家能绑，但要重新验证
        $this->openSite(102, 12);
        $this->addDomain('www.haichuan.cn', 102, 12)->assertCreated()->assertJsonPath('data.status', 'pending_txt');
    }

    /** 撤回 / 下线：域名还绑着，等官网机换上新清单再清节点缓存；恢复后再下线会再清 */
    public function test_withdraw_purges_cache_after_box_caught_up(): void
    {
        $site = $this->liveSite();
        $this->startStub();
        $d = $this->activate('www.haichuan.cn');
        $n = fn (): int => count($this->stubLog('POST .*/cache/purge'));
        $this->tick();
        $box = fn (int $seq) => file_put_contents((string) config('site_domain.box_status'), json_encode(['applied_source_seq' => $seq]));
        $box((int) $this->manifest()['seq']);
        DB::table('sites')->where('id', $d->site_id)->update(['offline' => true]);
        $this->tick();
        $this->assertSame('closed', $this->manifest()['sites'][0]['state']);
        $this->assertNull($this->manifest()['sites'][0]['dir']);
        $this->tick();
        $this->assertSame(0, $n(), '官网机还没换清单，不能清');
        $box((int) $this->manifest()['seq']);
        $this->fault('POST .*/cache/purge', ['http' => 500]);
        $this->tick();
        $this->assertSame(1, DB::table('site_domain_events')->where('action', 'cdn.purge_failed')->count());
        $before = $n();
        $this->tick(301);
        $this->assertSame($before + 2, $n());
        $this->tick(301);
        $this->tick(301);
        $this->assertSame($before + 2, $n(), '清过就不再清');
        // 恢复上线不清；再下线、官网机一直没跟上：10 分钟后也要清
        DB::table('sites')->where('id', $d->site_id)->update(['offline' => false]);
        $this->tick();
        DB::table('sites')->where('id', $d->site_id)->update(['offline' => true]);
        $box(0);
        $this->tick();
        $this->tick();
        $this->assertSame($before + 2, $n());
        $this->tick(601);
        $this->assertSame($before + 4, $n());
        // 刷新额度用完：不调 CDN，提醒平台，解绑照样完成
        app(CdnSettings::class)->putRuntime('purge_used', 1000);
        $this->deleteJson("/api/v1/website/domains/{$d->id}", [], $this->gatewayHeaders())->assertOk();
        $this->tick();
        $this->assertSame('removed', $this->dom($d->id)->status);
        $this->assertSame($before + 4, $n());
        $this->assertSame('CDN_PURGE_QUOTA', DB::table('site_domain_events')->where('action', 'cdn.purge_failed')->orderByDesc('id')->value('error_code'));
        $this->assertSame('host', $this->manifest()['host_mode']);
    }

    /** 共用一个 CDN 网站：停用 / 解绑一家只动它自己的 */
    public function test_shared_mode_isolation(): void
    {
        $this->liveSite();
        $this->liveSite(102, 12);
        $this->startStub();
        $a = $this->activate('www.haichuan.cn');
        $b = $this->activate('www.beijing-b.cn', 102, 12);
        $s = $this->onlyServer();
        $this->assertCount(2, $s['https']['certificate_ids']);
        $this->assertSame(2, count($s['domains']));
        $this->assertTrue($s['http']['redirect_https']);
        $crtB = CdnResource::query()->where(['kind' => 'certificate', 'domain_id' => $b->id])->value('remote_id');
        $crtA = CdnResource::query()->where(['kind' => 'certificate', 'domain_id' => $a->id])->value('remote_id');
        $this->admin('POST', "domains/{$a->id}/suspend", ['reason' => '投诉'])->assertOk();
        $this->assertCount(2, $this->stubLog('POST .*/cache/purge'));
        $this->tick();
        $s = $this->onlyServer();
        $this->assertSame([$crtB], $s['https']['certificate_ids']);
        $this->assertSame(['www.beijing-b.cn'], array_column($s['domains'], 'domain'));
        $this->assertArrayHasKey($crtA, $this->stubState()['certs']);   // 证书留着
        $this->assertSame('active', $this->dom($b->id)->status);
        $this->assertSame([102], array_map(fn ($x) => DB::table('sites')->where('id', $x['site_id'])->value('company_id'), $this->manifest()['sites']));
        // 恢复：不重新申请证书
        $n = count($this->stubLog('POST /open/user/certificates/letsencrypt'));
        $this->admin('POST', "domains/{$a->id}/resume")->assertOk();
        $this->tick();
        $this->assertSame('active', $this->dom($a->id)->status);
        $this->assertCount($n, $this->stubLog('POST /open/user/certificates/letsencrypt'));
        $this->assertEqualsCanonicalizing([$crtA, $crtB], $this->onlyServer()['https']['certificate_ids']);
        // 解绑一家：另一家不动、网站不删
        $this->admin('DELETE', "domains/{$a->id}")->assertOk();
        $this->tick();
        $this->assertSame('removed', $this->dom($a->id)->status);
        $this->assertSame([$crtB], $this->onlyServer()['https']['certificate_ids']);
        $this->assertSame([$crtB], array_keys($this->stubState()['certs']));
        $this->assertSame([], $this->stubLog('DELETE /open/user/servers/[^/]+'));
        // 换证书期间别家新签证书：跳转先关再开
        $c = $this->activate('www.haichuan-c.cn');
        $this->assertTrue($this->onlyServer()['http']['redirect_https']);
        $this->assertContains(false, array_map(static fn ($x) => $x['b']['redirect_https'], $this->stubLog('PUT .*/http')));
        $this->assertSame('active', $c->status);
    }

    public function test_per_company_mode_uses_separate_servers(): void
    {
        $this->liveSite();
        $this->liveSite(102, 12);
        $this->startStub(['site_mode' => 'per_company']);
        $a = $this->activate('www.haichuan.cn');
        $this->activate('www.beijing-b.cn', 102, 12);
        $this->assertCount(2, $this->stubState()['servers']);
        $this->assertCount(2, array_unique(array_map(static fn ($s) => $s['origin_keys'][0], $this->manifest()['sites'])));
        file_put_contents($this->stub.'/keep_last', '1');   // CDN 不让删最后一个域名：整个网站一起删
        $this->admin('DELETE', "domains/{$a->id}")->assertOk();
        $this->tick();
        $this->assertSame('removed', $this->dom($a->id)->status);
        $this->assertSame(['www.beijing-b.cn'], array_column($this->onlyServer()['domains'], 'domain'));
    }

    // ------------------------------------------------------------------ 故障

    public static function faults(): array
    {
        return [
            '业务码非 0' => [['status' => 200, 'body' => ['code' => 50001, 'message' => 'x']], 'CDN_REJECTED'],
            '401' => [['status' => 401], 'CDN_KEY_INVALID'],
            '403' => [['status' => 403], 'CDN_FORBIDDEN'],
            '409' => [['status' => 409], 'CDN_CONFLICT'],
            '500' => [['status' => 500], 'CDN_UNAVAILABLE'],
            '502 网页' => [['status' => 502, 'body' => '<html>bad gateway</html>'], 'CDN_UNAVAILABLE'],
            '看不懂的回包' => [['status' => 200, 'body' => '<html>ok</html>'], 'CDN_SCHEMA'],
            '跳转' => [['status' => 302, 'body' => '', 'headers' => ['Location: http://127.0.0.1:1/']], 'CDN_REDIRECT'],
            '超时' => [['sleep' => 1.4, 'status' => 500], 'CDN_TIMEOUT'],
        ];
    }

    /** 建网站时出各种错：记下原因、不重复建、修好后能接着走完 */
    #[DataProvider('faults')]
    public function test_create_fault_then_recovers(array $fault, string $code): void
    {
        $this->liveSite();
        $this->startStub();
        config(['site_domain.cdn_timeout' => 1]);
        $id = $this->ready('www.haichuan.cn');
        $this->fault('POST /open/user/servers', $fault);
        $this->tick();
        $d = $this->dom($id);
        $this->assertSame($code, $d->error_code);
        $this->assertContains($d->status, ['cdn_creating', 'failed']);
        usleep(600000);
        if ($d->status === 'failed') {
            $this->admin('POST', "domains/$id/recheck")->assertOk();
        }
        $this->tick(120);
        $this->assertSame('pending_cname', $this->dom($id)->status, (string) $this->dom($id)->error_message);
        $this->onlyServer();
        $this->dnsFake->set('www.haichuan.cn', 'CNAME', [(string) $this->dom($id)->cname_target]);
        $this->tick();
        $this->assertSame('active', $this->dom($id)->status);
    }

    /** 请求其实做成了、但回的是 5xx：下次先查再决定，不能建出第二个 */
    public function test_uncertain_writes_are_adopted_not_repeated(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $this->fault('POST /open/user/servers', ['apply' => true, 'status' => 504]);
        $this->fault('POST .*/headers', ['apply' => true, 'status' => 500]);
        $this->fault('POST /open/user/certificates/letsencrypt', ['apply' => true, 'status' => 500]);
        $this->fault('PUT .*/https', ['apply' => true, 'status' => 500]);
        $this->tick();
        $this->assertSame('CDN_UNAVAILABLE', $this->dom($id)->error_code);
        $this->tick();
        $this->tick(130);
        $this->assertSame('pending_cname', $this->dom($id)->status);
        $this->assertCount(1, $this->stubState()['headers']);
        $this->dnsFake->set('www.haichuan.cn', 'CNAME', [(string) $this->dom($id)->cname_target]);
        for ($i = 0; $i < 4; $i++) {
            $this->tick(130);
        }
        $this->assertSame('active', $this->dom($id)->status);
        $this->assertCount(1, $this->stubState()['servers']);
        $this->assertCount(1, $this->stubState()['certs']);
        $this->assertCount(1, $this->stubLog('POST /open/user/servers'));
        $this->assertCount(1, $this->stubLog('POST /open/user/certificates/letsencrypt'));
    }

    public function test_rate_limit_honours_retry_after(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $this->fault('POST /open/user/servers', ['status' => 429, 'headers' => ['Retry-After: 900']]);
        $this->tick();
        $d = $this->dom($id);
        $this->assertSame(['cdn_creating', 'CDN_RATE_LIMITED'], [$d->status, $d->error_code]);
        $this->assertEqualsWithDelta(900, now()->diffInSeconds($d->next_run_at), 2);
        $this->postJson("/api/v1/website/domains/$id/check", [], $this->gatewayHeaders())->assertOk();   // 客户点检测也不提前
        $n = count($this->stubLog('POST /open/user/servers'));
        $this->tick(300);
        $this->assertCount($n, $this->stubLog('POST /open/user/servers'));
        $this->tick(700);
        $this->assertSame('pending_cname', $this->dom($id)->status);
    }

    public function test_retries_have_a_cap_and_key_problem_waits(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $this->fault('POST /open/user/servers', ['status' => 500], 8);
        for ($i = 0; $i < 8; $i++) {
            $this->tick(3700);
        }
        $this->assertSame(['failed', 'cdn_creating'], [$this->dom($id)->status, $this->dom($id)->failed_step]);
        $n = count($this->stubLog());
        $this->tick(3700 * 3);
        $this->assertSame([], array_filter(array_slice($this->stubLog(), $n), static fn ($r) => $r['m'] !== 'GET'));
        $this->postJson("/api/v1/website/domains/$id/check", [], $this->gatewayHeaders())->assertOk();
        $this->fault('GET .*', ['status' => 401], 40);
        $this->fault('POST .*', ['status' => 401], 40);
        for ($i = 0; $i < 10; $i++) {
            $this->tick(3700);
        }
        $this->assertSame(['cdn_creating', 'CDN_KEY_INVALID'], [$this->dom($id)->status, $this->dom($id)->error_code]);   // 平台的问题不判客户失败
        $this->assertNotEmpty(array_filter($this->notes, static fn ($x) => str_contains($x['title'], '密钥')));
        file_put_contents($this->stub.'/faults.json', '[]');
        $this->tick(3700);
        $this->assertSame('pending_cname', $this->dom($id)->status);
    }

    public function test_header_not_supported_falls_back_to_ip_only(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $this->fault('POST .*/headers', ['status' => 403], 5);
        $this->tick();
        $this->assertSame('pending_cname', $this->dom($id)->status);
        $this->admin('GET', 'settings')->assertJsonPath('data.origin_auth.mode', 'ip_only')->assertJsonPath('data.origin_auth.header_supported', false);
        $this->assertNotNull($this->admin('GET', 'settings')->json('data.origin_auth.warning'));
        $this->assertSame('ip_only', $this->manifest()['sites'][0]['origin_auth']);
        file_put_contents($this->stub.'/faults.json', '[]');
        $this->admin('POST', 'origin-auth/retry')->assertOk()->assertJsonPath('data.origin_auth.mode', 'header_ip')->assertJsonPath('data.origin_auth.warning', null);
        $this->assertSame('header_ip', $this->manifest()['sites'][0]['origin_auth']);
    }

    /** 请求头不支持、IP 名单又是空的：不能接入 */
    public function test_no_header_and_no_ips_refuses(): void
    {
        $this->liveSite();
        $this->startStub();
        file_put_contents($this->stub.'/egress.json', '{"groups":[]}');
        $id = $this->ready('www.haichuan.cn');
        $this->fault('POST .*/headers', ['status' => 403], 50);
        $this->tick();
        $this->assertSame('CDN_EGRESS_EMPTY', $this->dom($id)->error_code);
        $this->assertSame([], $this->manifest('egress.json')['ips']);
        $this->assertSame('header_ip', app(CdnSettings::class)->authMode('cdn007'));
    }

    public function test_egress_keeps_old_list_on_failure(): void
    {
        $this->liveSite();
        $this->startStub();
        $this->activate('www.haichuan.cn');
        file_put_contents($this->stub.'/egress.json', '{"x":[]}');
        $this->tick(3700);
        $this->assertSame(['203.0.114.10', '203.0.114.11'], $this->manifest('egress.json')['ips']);
        $this->assertNotNull($this->admin('GET', 'egress-ips')->json('data.error'));
        file_put_contents($this->stub.'/egress.json', '["203.0.114.50"]');
        $this->tick(3700);
        $this->assertContains('203.0.114.50', $this->manifest('egress.json')['ips']);
        $this->assertContains('203.0.114.10', $this->manifest('egress.json')['ips']);   // 先加后删
        $this->tick(90000);
        $this->tick(3700);
        $this->assertSame(['203.0.114.50'], $this->manifest('egress.json')['ips']);
    }

    /** 证书整体替换：读和写之间别人加了一张，不能冲掉 */
    public function test_cert_ids_merge_on_conflict(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $this->tick();
        $this->dnsFake->set('www.haichuan.cn', 'CNAME', [(string) $this->dom($id)->cname_target]);
        $this->fault('PUT .*/https', ['status' => 409, 'inject_cert' => 'crt_other']);
        $this->tick();
        $this->assertSame('active', $this->dom($id)->status);
        $this->assertSame(['crt_other', CdnResource::query()->where('kind', 'certificate')->value('remote_id')], $this->onlyServer()['https']['certificate_ids']);
    }

    /** 读不懂 HTTPS 配置就不写 */
    public function test_unreadable_https_config_is_never_overwritten(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $this->tick();
        $this->dnsFake->set('www.haichuan.cn', 'CNAME', [(string) $this->dom($id)->cname_target]);
        $this->fault('GET .*/https', ['status' => 200, 'body' => ['code' => 0, 'data' => ['enabled' => true]]], 3);
        $this->tick();
        $this->assertSame(['cert_issuing', 'CDN_SCHEMA'], [$this->dom($id)->status, $this->dom($id)->error_code]);
        $this->assertSame([], $this->stubLog('PUT .*/https'));
    }

    /** 真的开 4 个进程同时往一个网站绑证书：加锁后一张都不丢 */
    public function test_parallel_cert_binding_keeps_all(): void
    {
        $this->startStub();
        file_put_contents($this->stub.'/slow_put', '1');
        $this->stubState(['n' => 9, 'headers' => [], 'certs' => [], 'wl' => [], 'servers' => ['srv_1' => ['id' => 'srv_1', 'name' => 'n', 'cname' => 'x.y', 'domains' => [], 'http' => [], 'https' => ['enabled' => false, 'ports' => [], 'certificate_ids' => []]]]]);
        $db = $this->publishRoot.'/par.sqlite';
        touch($db);
        $env = ['DB_DATABASE' => $db, 'DB_CONNECTION' => 'sqlite', 'CACHE_STORE' => 'file', 'APP_ENV' => 'testing', 'APP_KEY' => (string) config('app.key'), 'STUB_BASE' => config('site_domain.cdn_test_base'), 'PATH' => getenv('PATH'), 'QUEUE_CONNECTION' => 'sync'];
        config(['database.connections.par' => ['driver' => 'sqlite', 'database' => $db, 'prefix' => '']]);
        (require app_path('SiteDomain/Database/migrations/2026_12_23_100000_create_site_domain_tables.php'));
        DB::connection('par')->statement('CREATE TABLE site_cdn_resources (id integer primary key autoincrement, driver, kind, scope, name, remote_id, server_remote_id, domain_id, cname, status, secret_enc, secret_prev_enc, submitted_at, meta, created_at, updated_at)');
        $ins = static fn (array $r): int => DB::connection('par')->table('site_cdn_resources')->insertGetId($r + ['driver' => 'cdn007', 'scope' => 'shared', 'status' => 'ready']);
        $ins(['kind' => 'server', 'name' => 'n', 'remote_id' => 'srv_1']);
        $procs = [];
        for ($i = 1; $i <= 4; $i++) {
            $procs[] = proc_open([PHP_BINARY, __DIR__.'/bind-worker.php', (string) $ins(['kind' => 'certificate', 'name' => "c$i.cn", 'remote_id' => "crt_p$i"])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$i], base_path(), $env);
        }
        foreach ($procs as $i => $p) {
            $o = stream_get_contents($pipes[$i + 1][1]).stream_get_contents($pipes[$i + 1][2]);
            $this->assertSame('done', $o);
            proc_close($p);
        }
        $this->assertEqualsCanonicalizing(['crt_p1', 'crt_p2', 'crt_p3', 'crt_p4'], $this->onlyServer()['https']['certificate_ids']);
    }

    public function test_locks(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $l = Cache::lock('sitedom:d:'.$id, 900);
        $l->get();
        $this->tick();
        $this->assertSame('verified', $this->dom($id)->status);   // 同一个域名有人在处理：跳过
        $l->release();
        $s = Cache::lock('sitedom:cdn:cdn007:shared', 600);
        $s->get();
        $this->tick();
        $this->assertSame(['cdn_creating', 'CDN_BUSY'], [$this->dom($id)->status, $this->dom($id)->error_code]);
        $this->assertSame([], $this->writes());
        $s->release();
        $this->tick();
        $this->assertSame('pending_cname', $this->dom($id)->status);
    }

    /** 正在建的时候客户点了解绑：不再往前走，建出来的也清掉 */
    public function test_user_removes_while_creating(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $this->fault('PUT .*/config/cache', ['status' => 500]);
        $this->tick();
        $this->assertSame('cdn_creating', $this->dom($id)->status);
        $this->onlyServer();
        $this->deleteJson("/api/v1/website/domains/$id", [], $this->gatewayHeaders())->assertJsonPath('data.status', 'removing');
        $this->tick();
        $this->assertSame('removed', $this->dom($id)->status);
        $this->assertSame([], $this->stubState()['servers']);
    }

    /** 建网站超时后解绑：CDN 上那个也要找出来删掉 */
    public function test_remove_after_uncertain_create(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $this->fault('POST /open/user/servers', ['apply' => true, 'status' => 504]);
        $this->tick();
        $this->deleteJson("/api/v1/website/domains/$id", [], $this->gatewayHeaders())->assertOk();
        $this->tick();
        $this->assertSame('removed', $this->dom($id)->status);
        $this->assertSame([], $this->stubState()['servers']);
    }

    /** 解绑每一步都失败一次：能从断点接着清，占用不提前释放 */
    public function test_teardown_is_reentrant(): void
    {
        $this->liveSite();
        $this->startStub();
        $d = $this->activate('www.haichuan.cn');
        foreach (['DELETE .*/domains/[^/]+', 'PUT .*/https', 'DELETE /open/user/certificates/[^/]+', 'DELETE /open/user/servers/[^/]+'] as $m) {
            $this->fault($m, ['status' => 500]);
            $this->fault($m, ['apply' => true, 'status' => 500]);
        }
        $this->admin('DELETE', "domains/{$d->id}")->assertOk();
        for ($i = 0; $i < 12 && $this->dom($d->id)->status === 'removing'; $i++) {
            $this->assertSame('www.haichuan.cn', $this->dom($d->id)->claim_key);
            $this->tick(3700);
        }
        $this->assertSame(['removed', null], [$this->dom($d->id)->status, $this->dom($d->id)->claim_key]);
        $this->assertSame([[], []], [$this->stubState()['servers'], $this->stubState()['certs']]);
    }

    /** 网站上有不是我们加的域名：不删网站 */
    public function test_never_deletes_site_with_foreign_domain(): void
    {
        $this->liveSite();
        $this->startStub();
        $d = $this->activate('www.haichuan.cn');
        $s = $this->stubState();
        $k = array_key_first($s['servers']);
        $s['servers'][$k]['domains'][] = ['id' => 'dom_x', 'domain' => 'someone-else.cn'];
        $s['servers']['srv_foreign'] = ['name' => 'someone', 'id' => 'srv_foreign', 'cname' => 'q.r', 'https' => ['enabled' => false, 'ports' => [], 'certificate_ids' => []]] + $s['servers'][$k];
        $this->stubState($s);
        $this->admin('DELETE', "domains/{$d->id}")->assertOk();
        $this->tick();
        $this->assertSame(['removing', 'CDN_SITE_NOT_EMPTY'], [$this->dom($d->id)->status, $this->dom($d->id)->error_code]);
        $this->assertSame([], $this->stubLog('DELETE /open/user/servers/[^/]+'));
        $this->assertSame([], $this->stubLog('.*srv_foreign.*'));
    }

    /** 计费只收本账号已购的套餐 / 流量包；按量付费在每一层都过不去 */
    public function test_billing_only_owned_packages(): void
    {
        $this->liveSite();
        $this->settings(['billing_method' => 'pay_as_you_go'])->assertStatus(422);   // 模拟驱动下也不收
        $this->startStub();
        $this->admin('POST', 'test')->assertOk()->assertJsonPath('data.packages.0.kind', 'package')->assertJsonPath('data.packages.1.id', 'tp_1')->assertJsonPath('data.packages.1.kind', 'traffic_package')
            ->assertJsonPath('data.packages.1.billing_method', 'traffic_package')->assertJsonPath('data.steps.3.key', 'traffic_packages');
        foreach ([['pay_as_you_go', ''], ['pay_as_you_go', 'pri_1'], ['traffic', 'tp_1'], ['bandwidth', 'pkg_1'], ['package', ''], ['package', 'pkg_other'], ['package', 'tp_1'], ['traffic_package', 'pkg_1'], ['traffic_package', 'tp_old'], ['traffic_package', '']] as [$m, $s]) {
            $this->settings(['billing_method' => $m, 'billing_source_id' => $s])->assertStatus(422)->assertJsonPath('code', 'CDN_SETTINGS_INVALID');
        }
        $this->settings(['billing_source_id' => ''])->assertStatus(422);
        $this->fault('GET /open/user/traffic-packages', ['status' => 403]);
        $this->settings(['billing_method' => 'traffic_package', 'billing_source_id' => 'tp_1'])->assertStatus(422);   // 核对不了就不保存
        $this->assertSame(['package', 'pkg_1'], [app(CdnSettings::class)->data()['billing_method'], app(CdnSettings::class)->data()['billing_source_id']]);
        $this->settings(['billing_method' => 'traffic_package', 'billing_source_id' => 'tp_1'])->assertOk();
        $id = $this->ready('www.haichuan.cn');
        // 直接改库塞进按量付费：建网站前再查一次，仍然不发创建请求，也不判客户失败
        $row = DB::table('site_cdn_settings')->where('id', 1);
        $good = $row->value('data');
        DB::table('site_cdn_settings')->where('id', 1)->update(['data' => json_encode(['billing_method' => 'pay_as_you_go', 'billing_source_id' => ''] + json_decode($good, true))]);
        app()->forgetInstance(CdnSettings::class);
        $this->tick();
        $this->assertSame([], $this->writes());
        $this->assertNotSame('failed', $this->dom($id)->status);
        DB::table('site_cdn_settings')->where('id', 1)->update(['data' => $good]);
        app()->forgetInstance(CdnSettings::class);
        $this->tick(3700);
        $this->assertSame('pending_cname', $this->dom($id)->status);
        $b = $this->stubLog('POST /open/user/servers')[0]['b'];
        $this->assertSame(['traffic_package', 'tp_1'], [$b['billing_method'], $b['billing_source_id']]);
    }

    public function test_driver_refuses_unregistered(): void
    {
        $this->startStub();
        $drv = app(CdnManager::class)->driver('cdn007');
        foreach ([new CdnResource(['driver' => 'cdn007', 'kind' => 'server', 'remote_id' => 'srv_1']), CdnResource::query()->create(['driver' => 'fake', 'kind' => 'server', 'scope' => 's', 'name' => 'n', 'remote_id' => 'srv_1'])] as $r) {
            try {
                $drv->egressIps($r);
                $this->fail('应拒绝');
            } catch (CdnError $e) {
                $this->assertSame('CDN_NOT_REGISTERED', $e->errorCode);
            }
        }
        $this->assertSame([], array_filter($this->stubLog(), static fn ($r) => str_contains($r['p'], '/servers')));
    }

    /** 备案硬门：就算状态被人直接改库推过去，也不会往 CDN 加域名 */
    public function test_icp_gate_blocks_even_with_forged_status(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->addDomain('www.haichuan.cn')->json('data.id');
        foreach ([['icp_review' => 'pending', 'txt_verified_at' => now()], ['icp_review' => 'approved', 'txt_verified_at' => null], ['icp_review' => 'approved', 'txt_verified_at' => now(), 'icp' => ''], ['icp_review' => 'not_required', 'txt_verified_at' => now(), 'icp' => 'x']] as $f) {
            SiteDomain::query()->whereKey($id)->update($f + ['status' => 'cdn_creating', 'claim_key' => 'www.haichuan.cn', 'next_run_at' => now()]);
            app(DomainEngine::class)->advance($id);
            $this->assertSame(['failed', 'ICP_GATE'], [$this->dom($id)->status, $this->dom($id)->error_code]);
        }
        $this->assertSame([], $this->writes());
    }

    public function test_cert_failure_retry_and_limit(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $this->tick();
        file_put_contents($this->stub.'/cert_delay.json', '999999');
        $this->dnsFake->set('www.haichuan.cn', 'CNAME', [(string) $this->dom($id)->cname_target]);
        $this->tick();
        for ($n = 1; $n <= 3; $n++) {
            $s = $this->stubState();
            $s['certs'][array_key_last($s['certs'])]['fail'] = 'failed';
            $this->stubState($s);
            $this->tick();
            $this->assertSame(['failed', 'CERT_FAILED', 'failed'], [$this->dom($id)->status, $this->dom($id)->error_code, $this->dom($id)->cert_status]);
            $this->postJson("/api/v1/website/domains/$id/check", [], $this->gatewayHeaders())->assertOk();
            $this->tick();
            $this->assertLessThanOrEqual(1, count($this->stubState()['certs']));   // 旧的删掉再申请
        }
        $this->assertSame(['failed', 'CERT_LIMIT'], [$this->dom($id)->status, $this->dom($id)->error_code]);
        $this->assertCount(3, $this->stubLog('POST /open/user/certificates/letsencrypt'));
        file_put_contents($this->stub.'/cert_delay.json', '0');
        $this->tick(8 * 86400);
        $this->postJson("/api/v1/website/domains/$id/check", [], $this->gatewayHeaders())->assertOk();
        $this->tick();
        $this->assertSame('active', $this->dom($id)->status);
    }

    public function test_cert_timeout(): void
    {
        $this->liveSite();
        $this->startStub();
        $id = $this->ready('www.haichuan.cn');
        $this->tick();
        file_put_contents($this->stub.'/cert_delay.json', '9000');
        $this->dnsFake->set('www.haichuan.cn', 'CNAME', [(string) $this->dom($id)->cname_target]);
        $this->tick();
        $this->tick(7300);
        $this->assertSame(['failed', 'CERT_TIMEOUT'], [$this->dom($id)->status, $this->dom($id)->error_code]);
        // 超时后其实签好了：重试直接用，不再申请
        $this->tick(3000);
        $this->postJson("/api/v1/website/domains/$id/check", [], $this->gatewayHeaders())->assertOk();
        $this->tick();
        $this->assertSame('active', $this->dom($id)->status);
        $this->assertCount(1, $this->stubLog('POST /open/user/certificates/letsencrypt'));
    }

    public function test_daily_check_notifies_then_unbinds(): void
    {
        $this->liveSite();
        $this->startStub();
        $d = $this->activate('www.haichuan.cn');
        $this->notes = [];
        $this->dnsFake->down = config('site_domain.dns_servers');
        $this->tick(86400);
        $this->assertSame(0, $this->dom($d->id)->dns_fail_days);   // DNS 自己坏了不算
        $this->dnsFake->down = [];
        $this->dnsFake->set($d->txtHost(), 'TXT', []);
        $this->tick(86400);
        $this->assertSame(1, $this->dom($d->id)->dns_fail_days);
        $this->admin('POST', "domains/{$d->id}/recheck")->assertOk()->assertJsonPath('data.dns_warning.days', 1);
        $this->tick();
        $this->assertSame(1, $this->dom($d->id)->dns_fail_days);   // 同一天不重复计
        $this->tick(86400);
        $this->assertSame([], $this->notes);
        $this->tick(86400);
        $this->assertSame(3, $this->dom($d->id)->dns_fail_days);
        $this->assertSame([101, true], [$this->notes[0]['company_id'], $this->notes[0]['to_admins']]);
        for ($i = 0; $i < 3; $i++) {
            $this->tick(86400);
        }
        $this->assertSame('active', $this->dom($d->id)->status);
        $this->tick(86400);
        $this->assertSame(['removed', 'dns_broken'], [$this->dom($d->id)->status, $this->dom($d->id)->remove_reason]);
        $this->assertSame([], $this->stubState()['servers']);
    }

    public function test_recovery_resets_counter(): void
    {
        $this->liveSite();
        $this->startStub();
        $d = $this->activate('www.haichuan.cn');
        $this->dnsFake->set('www.haichuan.cn', 'CNAME', ['elsewhere.net']);
        $this->tick(86400);
        $this->tick(86400);
        $this->assertSame(2, $this->dom($d->id)->dns_fail_days);
        $this->dnsFake->set('www.haichuan.cn', 'CNAME', [$d->cname_target]);
        $this->postJson("/api/v1/website/domains/{$d->id}/check", [], $this->gatewayHeaders())->assertOk()->assertJsonPath('data.dns_warning', null);
        $this->assertSame(0, $this->dom($d->id)->dns_fail_days);
    }

    public function test_cert_expiry_notices(): void
    {
        $this->liveSite();
        $this->startStub();
        $d = $this->activate('www.haichuan.cn');
        $this->notes = [];
        $this->fault('POST /open/user/certificates/[^/]+/renew', ['status' => 500], 99);
        for ($i = 0; $i < 86; $i++) {
            $this->tick(86400);
        }
        $t = array_values(array_map(static fn ($n) => $n['company_id'], array_filter($this->notes, static fn ($n) => str_contains($n['title'], '证书'))));
        $this->assertSame([1, 1, 101], $t);   // 30 天、7 天各提醒平台一次，7 天时也提醒客户
        $this->assertSame('expiring', $this->dom($d->id)->cert_status);
    }

    public function test_key_expiry_notice(): void
    {
        $this->startStub(['key_expires_on' => now()->addDays(35)->toDateString()]);
        $this->tick(3700);
        $this->assertSame([], $this->notes);
        $this->tick(6 * 86400);
        $this->tick(86400);
        $this->assertCount(1, $this->notes);
        $this->assertSame(1, $this->notes[0]['company_id']);
        $this->tick(23 * 86400);
        $this->assertCount(2, $this->notes);
    }

    public function test_key_rotation(): void
    {
        $this->liveSite();
        $this->startStub();
        $this->activate('www.haichuan.cn');
        $old = $this->manifest()['sites'][0]['origin_keys'][0];
        $this->admin('POST', 'rotate-origin-key')->assertOk()->assertJsonPath('data.rotating', 1);
        [$new, $prev] = $this->manifest()['sites'][0]['origin_keys'];
        $this->assertSame($old, $prev);
        $this->tick();
        $this->assertSame($old, array_values($this->stubState()['headers'])[0]['value']);   // 先等官网机同步
        $this->tick(200);
        $this->assertSame($new, array_values($this->stubState()['headers'])[0]['value']);
        $this->assertCount(1, $this->stubState()['headers']);
        $this->assertCount(2, $this->manifest()['sites'][0]['origin_keys']);
        $this->tick(1900);
        $this->assertSame([$new], $this->manifest()['sites'][0]['origin_keys']);
    }

    public function test_host_header_mode(): void
    {
        $this->liveSite();
        config(['site_domain.allow_header_host' => true]);
        $this->startStub(['host_mode' => 'header', 'origin' => ['host' => '203.0.114.200', 'host_header' => 'origin.beian-ours.cn']]);
        $d = $this->activate('www.haichuan.cn');
        $h = array_values(array_filter($this->stubState()['headers'], static fn ($x) => $x['name'] === 'X-Jdy-Site-Host'));
        $this->assertSame([['www.haichuan.cn'], 'www.haichuan.cn'], [$h[0]['domains'], $h[0]['value']]);
        $this->assertSame('active', $d->status);
        $this->assertSame('origin.beian-ours.cn', $this->onlyServer()['origin']['host_header']);
    }

    /** 回源协议 / 端口是设置项，默认 https 51101；改了以后已接入的网站跟着改，失败会重试 */
    public function test_origin_port_and_scheme(): void
    {
        $this->liveSite();
        $this->startStub();
        $o = fn () => array_intersect_key($this->onlyServer()['origin'], array_flip(['scheme', 'host', 'port', 'host_header']));
        $d = $this->activate('www.haichuan.cn');
        $this->assertEquals(['scheme' => 'https', 'host' => '203.0.114.200', 'port' => 51101, 'host_header' => ''], $o());
        $this->assertSame([], $this->stubLog('PUT .*/origins/.*'));   // 一致就不写
        $this->settings(['origin' => ['port' => 9443]])->assertOk();
        $this->fault('PUT .*/origins/.*', ['status' => 500]);
        $this->tick();
        $this->assertSame(51101, $o()['port']);
        $this->tick();
        $this->assertCount(1, $this->stubLog('PUT .*/origins/.*'));   // 5 分钟内不反复试
        $this->tick(301);
        $this->assertEquals(['scheme' => 'https', 'host' => '203.0.114.200', 'port' => 9443, 'host_header' => ''], $o());
        $this->assertSame('https://203.0.114.200:9443', $this->onlyServer()['origin']['address']);
        $this->assertSame('active', $this->dom($d->id)->status);
        // 共用网站时不能指定回源 Host（会让所有客户域名变成同一个）；没验证过的备选选不了
        $this->settings(['origin' => ['host_header' => 'origin.beian-ours.cn']])->assertStatus(422)->assertJsonPath('data.errors.0.path', 'origin.host_header');
        $this->settings(['host_mode' => 'header', 'origin' => ['host_header' => 'origin.beian-ours.cn']])->assertStatus(422)->assertJsonPath('data.errors.0.path', 'host_mode');
    }

    /** CDN 自己填了回源 Host：清空；清不掉就告诉平台 */
    public function test_origin_host_header_filled_by_cdn(): void
    {
        $this->liveSite();
        $this->startStub();
        file_put_contents($this->stub.'/auto_host', '203.0.114.200');
        $this->activate('www.haichuan.cn');
        $this->assertSame('', $this->onlyServer()['origin']['host_header']);
        $this->assertSame(0, DB::table('site_domain_events')->where('action', 'cdn.host_header')->count());
    }

    /** 测试连接：密钥不对和端口没放行是两条不同的提示 */
    public function test_connection_separates_key_and_port(): void
    {
        $this->startStub();
        $port = (int) parse_url((string) config('site_domain.cdn_test_base'), PHP_URL_PORT);
        $probe = app(\App\SiteDomain\Services\OriginProbe::class);
        $at = static fn (int $p, string $s = 'http'): array => $probe->check(['scheme' => $s, 'host' => '127.0.0.1', 'port' => $p, 'host_header' => '']);
        $this->assertTrue($at($port)['ok']);
        $this->assertSame('ORIGIN_TLS_FAILED', $at($port, 'https')['code']);
        $this->assertSame('ORIGIN_PORT_REFUSED', $at(1)['code']);
        config(['site_domain.origin_probe' => false]);   // 开发服：连不上不报错
        $this->assertSame([null, 'ORIGIN_PROBE_SKIPPED'], [$at(1)['ok'], $at(1)['code']]);
        config(['site_domain.origin_probe' => true]);
        $this->assertNull($probe->check(['scheme' => 'https', 'host' => '', 'port' => 51101])['ok']);
        $this->mock(\App\SiteDomain\Services\OriginProbe::class)->shouldReceive('check')->andReturn(['ok' => false, 'code' => 'ORIGIN_PORT_BLOCKED', 'message' => '端口']);
        $this->admin('POST', 'test')->assertOk()->assertJsonPath('data.ok', true)->assertJsonPath('data.error', null)->assertJsonPath('data.origin.code', 'ORIGIN_PORT_BLOCKED');
        $this->fault('GET /open/user/profile', ['status' => 401]);
        $r = $this->admin('POST', 'test')->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.error.code', 'CDN_KEY_INVALID')->assertJsonPath('data.origin.code', 'ORIGIN_PORT_BLOCKED');
        $this->assertStringContainsString('密钥', $r->json('data.error.message'));
    }

    public function test_traffic_and_alerts(): void
    {
        $this->liveSite();
        $this->startStub(['traffic' => ['quota_gb' => 1]]);
        $this->activate('www.haichuan.cn');
        $this->notes = [];
        file_put_contents($this->stub.'/ranking.json', json_encode([['value' => 'www.haichuan.cn', 'requests' => 10, 'bytes' => 400000000], ['value' => 'scan.example', 'requests' => 1, 'bytes' => 5]]));
        $this->tick(3700);
        $u = $this->admin('GET', 'usage')->assertOk()->assertJsonPath('data.companies.0.company_id', 101)->assertJsonPath('data.companies.0.domains.0.domain', 'www.haichuan.cn')->json('data');
        $this->assertGreaterThan(0, $u['quota']['used_bytes']);
        $this->assertGreaterThan(0, $u['other']['bytes']);
        file_put_contents($this->stub.'/ranking.json', json_encode([['value' => 'www.haichuan.cn', 'requests' => 10, 'bytes' => 1000000000]]));
        $this->tick(3700);
        $this->tick(3700);
        $this->assertCount(1, array_filter($this->notes, static fn ($n) => str_contains($n['title'], '流量')));
        $this->admin('GET', 'usage')->assertJsonPath('data.quota.level', 'critical');
    }

    public function test_whitelist_once(): void
    {
        $this->liveSite();
        $this->startStub();
        $d = $this->activate('www.haichuan.cn');
        $this->admin('POST', "domains/{$d->id}/whitelist")->assertStatus(422)->assertJsonPath('code', 'DOMAIN_CONFIRM_REQUIRED');
        $this->assertSame([], $this->stubLog('POST .*whitelist.*'));   // 从不自动提交
        $this->fault('POST .*whitelist.*', ['apply' => true, 'status' => 500]);
        $this->admin('POST', "domains/{$d->id}/whitelist", ['confirm' => true])->assertStatus(502);
        $this->admin('POST', "domains/{$d->id}/whitelist", ['confirm' => true])->assertStatus(409)->assertJsonPath('code', 'DOMAIN_WHITELIST_SUBMITTED');
        $this->assertCount(1, $this->stubLog('POST .*whitelist.*'));
    }

    /** 出错的回包里带着密钥：库、日志、接口都不能出现 */
    public function test_secret_not_in_logs_or_events(): void
    {
        $this->liveSite();
        $this->startStub();
        $seen = '';
        Log::listen(function ($m) use (&$seen): void {
            $seen .= $m->message.json_encode($m->context, JSON_UNESCAPED_UNICODE);
        });
        $id = $this->ready('www.haichuan.cn');
        $this->fault('POST /open/user/servers', ['status' => 401, 'body' => ['code' => 40100, 'message' => 'bad key AKIDSTUB12345678 / SECRETSTUB1234567890abcdef']]);
        $this->tick();
        $this->assertSame('CDN_KEY_INVALID', $this->dom($id)->error_code);
        $this->assertStringContainsString('site.cdn.failed', $seen);
        $all = $seen.json_encode(DB::table('site_domain_events')->get()).json_encode(DB::table('site_domains')->get()).$this->admin('GET', 'domains')->getContent().$this->admin('GET', 'events')->getContent()
            .$this->getJson('/api/v1/website/domains', $this->gatewayHeaders())->getContent().json_encode($this->notes);
        $this->assertStringNotContainsString('AKIDSTUB12345678', $all);
        $this->assertStringNotContainsString('SECRETSTUB1234567890abcdef', $all);
        // 客户看不到技术细节
        $this->assertStringNotContainsString('HTTP 401', $this->getJson('/api/v1/website/domains', $this->gatewayHeaders())->getContent());
        // 替身记录的请求：密钥只在请求头，不在路径、参数、正文
        $this->assertStringNotContainsString('SECRETSTUB', (string) file_get_contents($this->stub.'/log'));
    }

    public function test_driver_switch_rules(): void
    {
        config(['site_domain.simulate_dns' => true]);
        $this->liveSite();
        $this->settings(['enabled' => true, 'plan_limits' => ['default' => 5]])->assertOk();
        $this->activate('demo.example.com');
        $id = $this->addDomain('www.haichuan.cn')->json('data.id');
        $this->settings(['driver' => 'cdn007'])->assertStatus(409)->assertJsonPath('code', 'CDN_DRIVER_IN_USE')->assertJsonPath('data', ['count' => 2, 'can_force' => true]);
        $this->startStub(['confirm_driver_switch' => true]);
        $this->assertSame(['pending_txt', 'cdn007'], [$this->dom($id)->status, $this->dom($id)->driver]);
        $this->assertSame('removed', SiteDomain::query()->where('domain', 'demo.example.com')->value('status'));   // 演示域名不能带进真实环境
        $this->assertSame(0, CdnResource::query()->count());
        $this->settings(['driver' => 'fake', 'confirm_driver_switch' => true])->assertStatus(409)->assertJsonPath('data.can_force', false);
        $this->addDomain('demo2.example.com')->assertStatus(422);
    }

    public function test_live_check_command(): void
    {
        $this->startStub();
        $this->assertSame(0, Artisan::call('site-domain:live-check'));
        $o = Artisan::output();
        $this->assertStringContainsString('大陆基础套餐', $o);
        foreach (['private-name', '13800000000', 'SECRETSTUB', 'AKIDSTUB'] as $x) {
            $this->assertStringNotContainsString($x, $o);
        }
        $this->assertSame([], $this->writes());
        $w = ['--stage' => 'write', '--domain' => 'try.haichuan.cn'];
        $this->assertSame(1, Artisan::call('site-domain:live-check', $w));
        $this->assertSame(1, Artisan::call('site-domain:live-check', $w + ['--confirm' => 'try.haichuan.cn']));
        $this->assertSame([], $this->writes());
        $w += ['--confirm' => 'try.haichuan.cn', '--icp-confirmed' => true];
        $this->assertSame(0, Artisan::call('site-domain:live-check', $w));
        $this->assertStringContainsString('CNAME', Artisan::output());
        $this->fault('POST .*/check-dns', ['status' => 200, 'body' => ['code' => 0, 'data' => ['matches' => true]]], 2);
        $this->assertSame(0, Artisan::call('site-domain:live-check', $w));
        $this->assertStringContainsString('开 https：完成', Artisan::output());
        $this->assertCount(1, $this->stubLog('POST /open/user/servers'));
        $this->assertSame(0, Artisan::call('site-domain:live-check', ['--stage' => 'cleanup', '--domain' => 'try.haichuan.cn', '--confirm' => 'try.haichuan.cn']));
        $this->assertSame([[], [], 0], [$this->stubState()['servers'], $this->stubState()['certs'], CdnResource::query()->count()]);
    }

    public function test_rotation_idempotent_and_actor(): void
    {
        $this->assertSame(0, app(Keeper::class)->rotateKeys(SiteActor::system()));
    }
}
