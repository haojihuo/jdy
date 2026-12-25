<?php

namespace Tests\Feature\SiteDomain;

use App\SiteDomain\Http\OriginController;
use App\SiteDomain\Models\CdnResource;
use App\SiteDomain\Models\SiteDomain;
use App\SiteDomain\Services\CdnSettings;
use App\SiteDomain\Services\OriginManifest;
use App\SiteDomain\Services\Traffic;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 接口：开关、权限、占用、设置、模拟全流程、官网机清单、签名转发 */
class DomainApiTest extends TestCase
{
    use SiteDomainKit;

    private function fakeOn(array $over = []): void
    {
        $this->settings($over + ['enabled' => true, 'plan_limits' => ['default' => 3]])->assertOk();
    }

    public function test_switches_and_reasons(): void
    {
        $this->openSite();
        $get = fn () => $this->getJson('/api/v1/website/domains', $this->gatewayHeaders())->assertOk();
        config(['site_domain.enabled' => false]);
        $get()->assertJsonPath('data.reason', 'switch_off')->assertJsonPath('data.enabled', false);
        config(['site_domain.enabled' => true]);
        $get()->assertJsonPath('data.reason', 'platform_off');
        $this->addDomain('www.haichuan.cn')->assertStatus(409)->assertJsonPath('code', 'DOMAIN_FEATURE_OFF')->assertJsonPath('data.reason', 'platform_off');
        $this->settings(['enabled' => true, 'plan_limits' => ['default' => 0, 'plans' => ['JDY3' => 2]]])->assertOk();
        $get()->assertJsonPath('data.reason', 'quota_zero');
        $this->billing();
        $get()->assertJsonPath('data.enabled', true)->assertJsonPath('data.quota.max', 2)->assertJsonPath('data.simulated', true);
        $this->billing(['f_website' => 0]);
        $get()->assertJsonPath('data.reason', 'feature_not_in_plan');
        $this->addDomain('www.haichuan.cn')->assertStatus(403)->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN');
    }

    public function test_add_validation_quota_and_rate(): void
    {
        $this->openSite();
        $this->fakeOn(['plan_limits' => ['default' => 1]]);
        $this->addDomain('http://x.cn')->assertStatus(422)->assertJsonPath('code', 'DOMAIN_INVALID')->assertJsonPath('data.reason', 'has_scheme');
        $this->addDomain('a.007cdn.cn')->assertStatus(422)->assertJsonPath('code', 'DOMAIN_NOT_ALLOWED');
        $this->addDomain('www.haichuan.cn', 101, 11, ['icp' => ''])->assertStatus(422)->assertJsonPath('code', 'DOMAIN_ICP_INVALID');
        $this->addDomain('www.haichuan.cn', 101, 11, ['icp_declared' => 'yes'])->assertStatus(422)->assertJsonPath('code', 'DOMAIN_ICP_DECLARE_REQUIRED');
        $r = $this->addDomain('haichuan.cn')->assertCreated()->assertJsonPath('data.is_apex', true)->assertJsonPath('data.step', 2)
            ->assertJsonPath('data.records.0.host', '_jdy-site.haichuan.cn')->assertJsonPath('data.records.0.host_record', '_jdy-site')->assertJsonPath('data.records.1.host_record', '@')->assertJsonPath('data.records.1.value', null);
        $this->assertMatchesRegularExpression('/^jdy-site-verify=[a-f0-9]{32}$/', $r->json('data.records.0.value'));
        $this->assertNotNull($r->json('data.apex_hint'));
        $this->addDomain('HAICHUAN.cn.')->assertStatus(409)->assertJsonPath('code', 'DOMAIN_EXISTS');
        $this->addDomain('www.haichuan.cn')->assertStatus(409)->assertJsonPath('code', 'DOMAIN_QUOTA_EXCEEDED')->assertJsonPath('data', ['used' => 1, 'max' => 1]);
        for ($i = 0; $i < 7; $i++) {
            $this->addDomain('www.haichuan.cn')->assertStatus(409);
        }
        $this->addDomain('www.haichuan.cn')->assertStatus(429)->assertJsonPath('code', 'DOMAIN_TOO_FREQUENT');
    }

    public function test_cross_company_and_roles(): void
    {
        $this->openSite();
        $this->openSite(102, 12);
        $this->fakeOn();
        $id = $this->addDomain('www.haichuan.cn')->json('data.id');
        $other = $this->gatewayHeaders(102, 12);
        $this->postJson("/api/v1/website/domains/$id/check", [], $other)->assertStatus(404)->assertJsonPath('code', 'DOMAIN_NOT_FOUND');
        $this->postJson("/api/v1/website/domains/$id/primary", [], $other)->assertStatus(404);
        $this->deleteJson("/api/v1/website/domains/$id", [], $other)->assertStatus(404);
        $this->getJson('/api/v1/website/domains', $other)->assertOk()->assertJsonCount(0, 'data.items');
        $this->getJson('/api/v1/website/domains', $this->gatewayHeaders(101, 200))->assertStatus(403);   // 普通员工
        $this->getJson('/api/v1/website/domains')->assertStatus(403);                                      // 没有网关口令
        foreach ([['GET', 'settings'], ['PUT', 'settings'], ['POST', 'test'], ['GET', 'domains'], ['POST', "domains/$id/approve"], ['DELETE', "domains/$id"], ['GET', 'events'], ['GET', 'usage'], ['POST', 'rotate-origin-key']] as [$m, $p]) {
            $this->json($m, '/api/v1/website-admin/cdn/'.$p, [], $this->gatewayHeaders(101, 11, ['X-Company-Role' => 'super_admin']))->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ONLY');
            $this->json($m, '/api/v1/website-admin/cdn/'.$p, [], $this->gatewayHeaders(1, 1, ['X-Platform-Admin' => '1', 'X-Company-Role' => 'admin']))->assertStatus(403)->assertJsonPath('code', 'CDN_SUPER_ADMIN_ONLY');
        }
        $this->assertSame('pending_txt', $this->dom($id)->status);
        // 代建服务商的路径策略：domains 不在允许段里
        $src = (string) file_get_contents(app_path('SiteDelegate/config.php'));
        $this->assertStringNotContainsString("'domains'", $src);
    }

    public function test_squatting_expiry_and_claim(): void
    {
        $this->openSite();
        $this->openSite(102, 12);
        $this->fakeOn();
        // 甲先占着不验证，乙照样能加；乙先验证，归乙
        $a = $this->addDomain('www.haichuan.cn')->assertCreated()->json('data');
        $b = $this->addDomain('www.haichuan.cn', 102, 12)->assertCreated()->json('data');
        $this->assertNotSame($a['records'][0]['value'], $b['records'][0]['value']);
        $this->dnsFake->set('_jdy-site.www.haichuan.cn', 'TXT', [$b['records'][0]['value']]);
        $this->tick();
        $this->assertSame('verified', $this->dom($b['id'])->status);
        $this->assertSame('pending_txt', $this->dom($a['id'])->status);
        // 甲后来也放了自己的 TXT（域名控制权没变的话不可能，但要防住）：不能抢
        $this->dnsFake->set('_jdy-site.www.haichuan.cn', 'TXT', [$a['records'][0]['value'], $b['records'][0]['value']]);
        $this->tick(301);
        $this->assertSame(['failed', 'DOMAIN_TAKEN'], [$this->dom($a['id'])->status, $this->dom($a['id'])->error_code]);
        $this->openSite(103, 13);
        $this->addDomain('www.haichuan.cn', 103, 13)->assertStatus(409)->assertJsonPath('code', 'DOMAIN_TAKEN');
        // 7 天没验证自动释放
        $c = $this->addDomain('m.haichuan.cn')->json('data.id');
        $this->tick(7 * 86400 + 60);
        $this->assertSame(['removed', 'txt_expired'], [$this->dom($c)->status, $this->dom($c)->remove_reason]);
        $this->addDomain('m.haichuan.cn')->assertCreated();
    }

    public function test_check_limit_and_dns_outage(): void
    {
        $this->openSite();
        $this->fakeOn();
        $id = $this->addDomain('www.haichuan.cn')->json('data.id');
        $chk = fn () => $this->postJson("/api/v1/website/domains/$id/check", [], $this->gatewayHeaders());
        $chk()->assertOk()->assertJsonPath('data.records.0.ok', false);
        $this->dnsFake->down = config('site_domain.dns_servers');
        $chk()->assertOk()->assertJsonPath('data.records.0.ok', false);   // 查不到时保留上次结果
        $chk()->assertOk();
        $chk()->assertStatus(429)->assertJsonPath('code', 'DOMAIN_CHECK_LIMIT');
        $this->tick();
        $this->assertSame(['pending_txt', 'DNS_UNAVAILABLE'], [$this->dom($id)->status, $this->dom($id)->error_code]);
    }

    public function test_settings_secrets_never_leak(): void
    {
        $k = ['access_key_id' => 'AKIDLEAK99887766', 'access_key_secret' => 'SeCrEtLeAk0099887766'];
        $r = $this->settings($k)->assertOk()->assertJsonPath('data.credentials.filled', true)->assertJsonPath('data.credentials.access_key_id_tail', '7766')->assertJsonPath('data.credentials.days_left', 90)
            ->assertJsonPath('data.source_ip_hint.ips', ['198.51.100.7']);
        $all = $r->getContent().$this->admin('GET', 'settings')->getContent().$this->admin('GET', 'events')->getContent().json_encode(DB::table('site_cdn_settings')->first()).json_encode(DB::table('site_domain_events')->get());
        foreach ($k as $v) {
            $this->assertStringNotContainsString($v, $all);
        }
        $this->assertSame(array_values($k), app(CdnSettings::class)->credentials());
        $this->settings(['access_key_secret' => ''])->assertOk();   // 空串 = 不改
        $this->assertSame(array_values($k), app(CdnSettings::class)->credentials());
        $this->settings(['access_key_id' => 'x y'])->assertStatus(422)->assertJsonPath('code', 'CDN_SETTINGS_INVALID');
        $this->settings(['clear_credentials' => true])->assertOk()->assertJsonPath('data.credentials.filled', false);
        config(['site_domain.access_key_id' => 'ENVID12345', 'site_domain.access_key_secret' => 'ENVSECRET']);
        $this->admin('GET', 'settings')->assertJsonPath('data.credentials.source', 'env')->assertJsonPath('data.credentials.env_override', true);
        $this->settings($k)->assertStatus(422);
    }

    public function test_fake_driver_cannot_open_to_customers_in_production(): void
    {
        config(['site_domain.allow_fake' => false]);
        $r = $this->settings(['enabled' => true])->assertStatus(422)->assertJsonPath('code', 'CDN_SETTINGS_INVALID');
        $this->assertSame('driver', $r->json('data.errors.0.path'));
        $this->assertSame(0, (int) \Illuminate\Support\Facades\DB::table('site_cdn_settings')->value('enabled'));
        $this->settings(['enabled' => false])->assertOk();
        // 已经用真实 CDN 开放时，也不能直接切回模拟
        \Illuminate\Support\Facades\DB::table('site_cdn_settings')->update(['driver' => 'cdn007', 'enabled' => true]);
        $this->settings(['driver' => 'fake'])->assertStatus(422);
        $this->settings(['driver' => 'fake', 'enabled' => false])->assertOk();
    }

    public function test_settings_validation(): void
    {
        $this->admin('PUT', 'settings', ['enabled' => true, 'revision' => 99])->assertStatus(409)->assertJsonPath('code', 'CDN_SETTINGS_CONFLICT');
        $this->admin('PUT', 'settings', ['enabled' => true])->assertStatus(409);
        foreach ([['driver' => 'x'], ['origin' => ['host' => '127.0.0.1']], ['origin' => ['host' => '172.16.0.9']], ['origin' => ['host' => 'example.test']], ['origin' => ['port' => 70000]], ['origin' => 'x'], ['require_icp_review' => false],
            ['site_mode' => 'x'], ['cluster_id' => '../x'], ['extra_egress_ips' => ['0.0.0.0/0']], ['extra_blocked_domains' => ['a b']], ['plan_limits' => ['default' => -1]], ['cache' => ['html_ttl' => 1]], ['le_email' => 'x'],
            ['traffic' => ['cycle_start' => '2026-13-01']], ['key_expires_on' => 'soon'], ['enabled' => 'yes'], ['access_key_id' => ['a']]] as $bad) {
            $this->settings($bad)->assertStatus(422)->assertJsonPath('code', 'CDN_SETTINGS_INVALID');
        }
        $this->settings(['region' => 'overseas', 'require_icp_review' => false])->assertOk()->assertJsonPath('data.require_icp_review', false);
        $this->settings(['region' => 'mainland'])->assertOk()->assertJsonPath('data.require_icp_review', true)->assertJsonPath('data.icp_review_locked', true);
        $this->settings(['driver' => 'cdn007'])->assertOk()->assertJsonPath('data.ready', false)->assertJsonPath('data.missing', ['credentials', 'cluster_id', 'billing_source_id', 'origin.host']);
        $this->admin('POST', 'test')->assertOk()->assertJsonPath('data.ok', false)->assertJsonPath('data.error.code', 'CDN_NO_CREDENTIALS');
    }

    /** 模拟驱动整条走通：每个地方都能看出是模拟的，对外地址不受影响 */
    public function test_simulated_lifecycle(): void
    {
        config(['site_domain.simulate_dns' => true]);
        $site = $this->liveSite();
        $this->fakeOn();
        $id = $this->addDomain('demo.example.com')->assertCreated()->assertJsonPath('data.simulated', true)->json('data.id');
        $this->tick();
        $this->assertSame('verified', $this->dom($id)->status);
        $this->assertNull($this->manifest() === null ? null : ($this->manifest()['sites'][0] ?? null));
        $this->tick(3600);
        $this->assertSame(0, CdnResource::query()->count());   // 平台没确认备案：什么都不建
        $this->admin('POST', "domains/$id/approve", ['approved' => false])->assertStatus(422);
        $this->admin('POST', "domains/$id/approve", ['approved' => false, 'note' => '备案号对不上'])->assertOk()->assertJsonPath('data.icp_review', 'rejected');
        $this->tick();
        $this->assertSame(0, CdnResource::query()->count());
        $this->admin('POST', "domains/$id/approve")->assertOk();
        $this->tick();
        $d = $this->dom($id);
        $this->assertSame('pending_cname', $d->status);
        $this->assertStringEndsWith('.simulated-cdn.invalid', $d->cname_target);
        $this->tick();
        $this->tick();
        $r = $this->getJson('/api/v1/website/domains', $this->gatewayHeaders())->assertJsonPath('data.items.0.status', 'active')->assertJsonPath('data.items.0.is_primary', true)->assertJsonPath('data.items.0.cert.status', 'issued');
        $this->assertStringContainsString('（模拟）', $r->json('data.items.0.status_text'));
        $s = $this->getJson('/api/v1/website/site', $this->gatewayHeaders())->json('data.site');
        $this->assertSame([null, null], [$s['primary_domain'], $s['custom_url']]);
        $this->assertSame($s['platform_url'], $s['url']);
        $this->assertStringNotContainsString('demo.example.com', (string) file_get_contents($this->live($site['slug']).'/index.html'));
        // 清单
        $m = $this->manifest();
        $this->assertTrue($m['simulated']);
        $this->assertSame([['host' => 'demo.example.com', 'primary' => true, 'redirect_to' => null]], $m['sites'][0]['domains']);
        $this->assertSame($site['id'].'/v1', $m['sites'][0]['dir']);
        $this->assertSame(['127.0.0.1'], $this->manifest('egress.json')['ips']);
        $this->assertSame('0640', substr(sprintf('%o', fileperms($this->publishRoot.'/_origin/manifest.json')), -4));
        $this->assertSame([], $this->notes);   // 模拟时不真的发消息
        // 停用 → 清单里马上没有；恢复 → 回来
        $this->admin('POST', "domains/$id/suspend", ['reason' => '投诉'])->assertOk();
        $this->assertSame([], $this->manifest()['sites']);
        $this->getJson('/api/v1/website/domains', $this->gatewayHeaders())->assertJsonPath('data.items.0.suspend_reason', '投诉');
        $this->postJson("/api/v1/website/domains/$id/check", [], $this->gatewayHeaders())->assertStatus(409)->assertJsonPath('code', 'DOMAIN_SUSPENDED');
        $this->tick();
        $this->admin('POST', "domains/$id/resume")->assertOk();
        $this->tick();
        $this->tick();
        $this->assertSame('active', $this->dom($id)->status);
        // 解绑
        $this->deleteJson("/api/v1/website/domains/$id", [], $this->gatewayHeaders())->assertOk()->assertJsonPath('data.status', 'removing');
        $this->assertSame([], $this->manifest()['sites']);
        $this->tick();
        $this->deleteJson("/api/v1/website/domains/$id", [], $this->gatewayHeaders())->assertOk()->assertJsonPath('data.status', 'removed');
        $this->assertSame(0, CdnResource::query()->count());
    }

    public function test_tick_does_nothing_when_switch_off(): void
    {
        config(['site_domain.simulate_dns' => true]);
        $this->liveSite();
        $this->fakeOn();
        $id = $this->addDomain('demo.example.com')->json('data.id');
        config(['site_domain.enabled' => false]);
        $this->tick(120);
        $this->assertSame('pending_txt', $this->dom($id)->status);
        $this->assertSame(['before'], array_keys($this->dom($id)->dns_seen));   // 只有添加时记的「原来指向哪」，没有再查过
        $this->assertNull($this->dom($id)->checked_at);
    }

    public function test_plan_and_company_suspend_then_auto_resume(): void
    {
        config(['site_domain.simulate_dns' => true]);
        $this->liveSite();
        $this->fakeOn();
        $this->billing();
        $id = $this->addDomain('demo.example.com')->json('data.id');
        $this->tick();
        $this->plat['features'] = ['f_website' => 0];
        $this->tick();
        $this->assertSame(['suspended', 'plan'], [$this->dom($id)->status, $this->dom($id)->suspended_by]);
        $this->deleteJson('/api/v1/website/domains/999', [], $this->gatewayHeaders())->assertStatus(404);
        $this->plat['features'] = ['f_website' => 1];
        $this->tick();
        $this->assertSame('verified', $this->dom($id)->status);
        DB::table('sites')->where('company_id', 101)->update(['maintenance' => true, 'maintenance_reason' => 'company_suspended']);
        $this->tick();
        $this->assertSame('company', $this->dom($id)->suspended_by);
        // 平台停用的不会被自动恢复
        DB::table('sites')->where('company_id', 101)->update(['maintenance' => false, 'maintenance_reason' => null]);
        $this->tick();
        $this->admin('POST', "domains/$id/suspend", ['reason' => 'x'])->assertOk();
        $this->tick();
        $this->assertSame('suspended', $this->dom($id)->status);
    }

    public function test_manifest_states_and_seq(): void
    {
        config(['site_domain.simulate_dns' => true]);
        $site = $this->liveSite();
        $this->fakeOn();
        $this->activate('demo.example.com');
        $m = $this->manifest();
        $this->tick();
        $this->assertSame($m['seq'], $this->manifest()['seq']);   // 没变化不重写
        DB::table('sites')->where('id', $site['id'])->update(['maintenance' => true, 'maintenance_reason' => 'billing_expired']);
        $this->tick();
        $this->assertSame(['maintenance', null], [$this->manifest()['sites'][0]['state'], $this->manifest()['sites'][0]['dir']]);
        $this->assertSame($m['seq'] + 1, $this->manifest()['seq']);
        DB::table('sites')->where('id', $site['id'])->update(['maintenance' => false, 'offline' => true]);
        $this->tick();
        $this->assertSame('closed', $this->manifest()['sites'][0]['state']);
        unlink($this->publishRoot.'/_origin/manifest.json');
        $old = $this->manifest('egress.json')['seq'];
        $this->tick();
        $this->assertGreaterThan($m['seq'] + 2, $this->manifest()['seq']);   // 文件丢了也不倒退
        $this->assertSame($old, $this->manifest('egress.json')['seq']);
    }

    // ------------------------------------------------------------------ 官网机转发

    private function forward(string $what, array $body, array $over = [], ?string $key = null, ?string $signBody = null)
    {
        $s = \App\Site\Models\Site::query()->where('company_id', 101)->first();
        $json = (string) json_encode($body);
        $h = $over + ['Version' => '1', 'Site' => (string) $s->id, 'Host' => 'demo.example.com', 'Ip' => '198.51.100.23', 'Ts' => (string) now()->timestamp, 'Nonce' => bin2hex(random_bytes(16))];
        $h['Sign'] = $over['Sign'] ?? OriginController::sign($key ?? OriginManifest::forwardKey($s), '/site-api/v1/origin/'.$what, $h['Site'], $h['Host'], $h['Ip'], $h['Ts'], $h['Nonce'], $signBody ?? $json);
        $srv = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_FORWARDED_FOR' => '6.6.6.6'];
        foreach ($h as $k => $v) {
            $srv['HTTP_X_SITE_ORIGIN_'.strtoupper($k)] = $v;
        }

        return $this->call('POST', '/site-api/v1/origin/'.$what, [], [], [], $srv, $json);
    }

    public function test_signed_forward(): void
    {
        config(['site_domain.simulate_dns' => true]);
        $site = $this->liveSite();
        $this->fakeOn();
        $this->activate('demo.example.com');
        $lead = ['page' => 'home', 'fields' => ['name' => '张三', 'phone' => '13800000000', 'message' => '你好'], 't' => 5000];
        $this->forward('leads', $lead)->assertOk()->assertJsonPath('data.status', 'ok');
        $this->assertCount(1, $this->formWrites);
        // 访客 IP 用签名里的，不是官网机的、也不是伪造的 XFF
        $h = fn (string $ip): string => substr(hash_hmac('sha256', $ip, (string) config('app.key')), 0, 32);
        $this->assertStringNotContainsString($h('6.6.6.6'), json_encode(DB::table('site_leads_log')->get()));
        $this->assertSame(1, DB::table('site_leads_log')->count());
        $hash1 = DB::table('site_leads_log')->value('ip_hash');
        $this->forward('leads', ['fields' => ['name' => '李四', 'phone' => '13900000000', 'message' => '不同内容']] + $lead, ['Ip' => '198.51.100.99']);
        $this->assertNotSame($hash1, DB::table('site_leads_log')->orderByDesc('id')->value('ip_hash'));
        $this->forward('visit', ['p' => 'home'])->assertStatus(204);
        $this->assertSame(1, (int) DB::table('site_visits')->where('site_id', $site['id'])->sum('pv'));
        // 各种不对的都是 403
        $n = str_repeat('ab', 16);
        $this->forward('visit', ['p' => 'home'], ['Nonce' => $n])->assertStatus(204);
        foreach ([['Nonce' => $n], ['Ts' => (string) (now()->timestamp - 400)], ['Ts' => (string) (now()->timestamp + 400)], ['Host' => 'other.example.com'], ['Ip' => 'x'], ['Site' => '999'], ['Version' => '2'], ['Sign' => str_repeat('0', 64)], ['Sign' => '']] as $bad) {
            $this->forward('visit', ['p' => 'home'], $bad)->assertStatus(403)->assertJsonPath('code', 'ORIGIN_SIGN_INVALID');
        }
        $this->forward('visit', ['p' => 'home'], [], 'wrong-key')->assertStatus(403);
        $this->forward('visit', ['p' => 'home'], [], null, '{"p":"about"}')->assertStatus(403);   // 正文被改
        $this->assertSame(2, (int) DB::table('site_visits')->sum('pv'));
        $this->post('/site-api/v1/origin/items')->assertStatus(404);
        // 域名停用后不再收
        $this->admin('POST', 'domains/'.SiteDomain::query()->value('id').'/suspend', ['reason' => 'x']);
        $this->forward('visit', ['p' => 'home'])->assertStatus(403);
    }

    public function test_signature_vector(): void
    {
        foreach (json_decode((string) file_get_contents(__DIR__.'/sign-vector.json'), true) as $v) {
            [, , $path, $site, $host, $ip, $ts, $nonce] = explode("\n", $v['message']);
            $this->assertSame($v['sign'], OriginController::sign($v['forward_key'], $path, $site, $host, $ip, $ts, $nonce, $v['body']));
        }
    }

    public function test_usage_view_and_alerts(): void
    {
        $this->openSite();
        $this->settings(['traffic' => ['quota_gb' => 1, 'cycle_start' => now()->toDateString()]])->assertOk();
        $this->admin('GET', 'usage')->assertOk()->assertJsonPath('data.quota.level', 'ok')->assertJsonPath('data.purge.limit', 1000)->assertJsonPath('data.collected_at', null);
        $this->assertIsArray(app(Traffic::class)->view(9999)['days']);
        $this->admin('GET', 'egress-ips')->assertOk()->assertJsonPath('data.ips', [])->assertJsonPath('data.stale', true);
    }
}
