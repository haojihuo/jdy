<?php

namespace Tests\Feature;

use App\Site\Models\SiteVersion;
use App\Site\Publish\Publisher;
use App\Site\SiteService;
use App\SiteSafety\SafetyScanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** S5 · 内容安全：扫描规则、发布前检查（PublishGuard）、审核通过 / 驳回、词库与外链规则 */
class SiteAdminSafetyTest extends TestCase
{
    use RefreshDatabase;
    use SiteAdminSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpSiteAdmin();
        Http::preventStrayRequests();
        Http::fake($this->levelStub() + ['log.test/*' => Http::response(['ok' => true]), 'company.test/*' => Http::response([]), 'forms.test/*' => Http::response(['data' => []])]);
    }

    protected function tearDown(): void
    {
        $this->tearDownSiteAdmin();
        parent::tearDown();
    }

    public function test_scanner_rules(): void
    {
        DB::table('site_safety_domains')->insert(['domain' => 'evil.example', 'kind' => 'deny', 'created_at' => now(), 'updated_at' => now()]);
        $r = app(SafetyScanner::class)->scanConfig([
            'brand' => ['name' => '正规公司'],
            'pages' => [['key' => 'home', 'sections' => [
                ['id' => 's1', 'type' => 'text_image', 'props' => [
                    'body' => '<p>我们提供<b>赌</b>博以外的服务，<a href="https://cdn.evil.example/x">链接</a> 与 <a href="https://beian.miit.gov.cn/">备案</a></p>',
                    'title' => '网络赌场合作',
                    'link' => 'page:about',
                    'more' => 'https://unknown.example.org/p?a=1',
                ], 'source' => ['map' => ['title' => '毒品']]],
            ]]],
            'custom_css' => '.x{background:url(https://evil.example/a.png)}',
        ]);
        $this->assertSame('block', $r['verdict']);
        $by = collect($r['hits'])->groupBy('kind');
        $words = $by['word']->pluck('value')->all();
        $this->assertContains('网络赌场', $words);
        $this->assertNotContains('毒品', $words, 'source（表单 id 映射）不扫');
        $this->assertContains('赌博', $words, '富文本按可见文字匹配（<b> 拆开也能查到）');
        $links = $by['link']->keyBy('value');
        $this->assertSame('block', $links['cdn.evil.example']['level'], '黑名单含子域名');
        $this->assertSame('review', $links['unknown.example.org']['level']);
        $this->assertFalse($links->has('beian.miit.gov.cn'), '白名单放行');
        $this->assertFalse($links->has('evil.example'), 'custom_css 不扫（只有平台能写）');

        config(['site_admin.safety_link_mode' => 'deny_only']);
        $r2 = app(SafetyScanner::class)->scanText('看 https://unknown.example.org 和 https://evil.example/x');
        $this->assertSame(['evil.example'], collect($r2['hits'])->pluck('value')->all());

        $this->assertSame('pass', app(SafetyScanner::class)->scanText('普通的公司介绍')['verdict']);
    }

    public function test_publish_with_hit_goes_to_review_then_approve(): void
    {
        $site = $this->makeSite(5, 'acme-five');
        $this->setBrand($site, '博彩娱乐公司');

        $v = app(Publisher::class)->publish($site->refresh(), $this->tenantActor(5));
        $this->assertSame('pending_review', $v->status);
        $this->assertSame('pending', $site->refresh()->review_status);
        $rev = DB::table('site_safety_reviews')->where('site_id', $site->id)->first();
        $this->assertSame('pending', $rev->status);
        $this->assertSame('block', $rev->verdict);

        // 企业端能看到
        $this->getJson('/api/v1/website/review', $this->tenantHeaders(5))->assertOk()->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.hits.0.value', '博彩');
        // 别家看不到（没站点 404）
        $this->getJson('/api/v1/website/review', $this->tenantHeaders(6))->assertStatus(404);

        $list = $this->getJson('/api/v1/website-admin/safety/reviews?status=pending', $this->adminHeaders())->assertOk()->json('data');
        $this->assertSame(1, $list['pending_count']);
        // 有 block 级命中，放行必须写理由
        $this->postJson('/api/v1/website-admin/safety/reviews/'.$rev->id.'/approve', [], $this->adminHeaders())->assertStatus(422)->assertJsonPath('code', 'NOTE_REQUIRED');
        $this->postJson('/api/v1/website-admin/safety/reviews/'.$rev->id.'/approve', ['note' => '品牌名误伤，已核实'], $this->adminHeaders())
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $s = $site->refresh();
        $this->assertSame('none', $s->review_status);
        $this->assertSame('published', $s->status);
        $this->assertSame('live', SiteVersion::query()->find($v->id)->status);
        $this->postJson('/api/v1/website-admin/safety/reviews/'.$rev->id.'/approve', ['note' => 'x'], $this->adminHeaders())->assertStatus(409);

        // 同一份内容再发布：平台已放行过，不再拦
        $v2 = app(Publisher::class)->publish($s, $this->tenantActor(5));
        $this->assertSame('live', $v2->status);
    }

    public function test_reject_shows_reason_to_tenant_and_republish_clears(): void
    {
        $site = $this->makeSite(5, 'acme-five');
        $this->setBrand($site, '代开发票服务');
        $v = app(Publisher::class)->publish($site->refresh(), $this->tenantActor(5));
        $id = (int) DB::table('site_safety_reviews')->where('site_id', $site->id)->value('id');

        $this->postJson('/api/v1/website-admin/safety/reviews/'.$id.'/reject', ['reason' => ''], $this->adminHeaders())->assertStatus(422);
        $this->postJson('/api/v1/website-admin/safety/reviews/'.$id.'/reject', ['reason' => '含违法服务描述，请删除后重新发布'], $this->adminHeaders())
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->assertSame('rejected', $site->refresh()->review_status);
        $this->assertSame('rejected', SiteVersion::query()->find($v->id)->status);
        $this->getJson('/api/v1/website/review', $this->tenantHeaders(5))->assertOk()
            ->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.reason', '含违法服务描述，请删除后重新发布');

        // 改干净后重新发布 → 直接上线，驳回状态清掉
        $this->setBrand($site->refresh(), '正规技术服务');
        $v2 = app(Publisher::class)->publish($site->refresh(), $this->tenantActor(5));
        $this->assertSame('live', $v2->status);
        $this->assertSame('none', $site->refresh()->review_status);
    }

    public function test_word_and_domain_management(): void
    {
        $h = $this->adminHeaders();
        $this->postJson('/api/v1/website-admin/safety/words', ['words' => "测试词A\n测试词B，赌博", 'level' => 'review', 'category' => '测试'], $h)
            ->assertOk()->assertJsonPath('data.added', 2)->assertJsonPath('data.skipped', 1);
        $this->postJson('/api/v1/website-admin/safety/words', ['words' => ''], $h)->assertStatus(422);
        $w = $this->getJson('/api/v1/website-admin/safety/words?q=测试词', $h)->assertOk()->json('data.items');
        $this->assertCount(2, $w);
        $this->putJson('/api/v1/website-admin/safety/words/'.$w[0]['id'], ['enabled' => false, 'level' => 'block'], $h)->assertOk()
            ->assertJsonPath('data.enabled', false)->assertJsonPath('data.level', 'block');
        $this->assertSame(1, count(app(SafetyScanner::class)->scanText('测试词A 测试词B')['hits']), '停用的词不再命中');
        $this->deleteJson('/api/v1/website-admin/safety/words/'.$w[1]['id'], [], $h)->assertOk();
        $this->deleteJson('/api/v1/website-admin/safety/words/999999', [], $h)->assertStatus(404);
        // LIKE 通配符被转义
        foreach ($this->getJson('/api/v1/website-admin/safety/words?q=%25', $h)->json('data.items') as $it) {
            $this->assertStringContainsString('%', $it['word'], '「%」按字面匹配，不是通配');
        }

        $this->postJson('/api/v1/website-admin/safety/domains', ['domain' => 'https://Bad.Example.com/path', 'kind' => 'deny'], $h)
            ->assertStatus(201)->assertJsonPath('data.domain', 'bad.example.com');
        $this->postJson('/api/v1/website-admin/safety/domains', ['domain' => 'bad.example.com'], $h)->assertStatus(409);
        foreach (['', 'localhost', 'a b.com', '<script>.com', str_repeat('a', 300).'.com'] as $bad) {
            $this->postJson('/api/v1/website-admin/safety/domains', ['domain' => $bad], $h)->assertStatus(422);
        }
        $d = $this->getJson('/api/v1/website-admin/safety/domains', $h)->assertOk()->json('data');
        $this->assertSame('review_unknown', $d['mode']);
        $this->assertTrue(collect($d['items'])->contains('domain', 'bad.example.com'));

        $chk = $this->postJson('/api/v1/website-admin/safety/check', ['text' => '<script>alert(1)</script>访问 https://x.bad.example.com 了解赌博'], $h)->assertOk()->json('data');
        $this->assertSame('block', $chk['verdict']);
        foreach ($chk['hits'] as $hit) {
            $this->assertStringNotContainsString('<script>', $hit['excerpt'], '摘录是纯文字');
        }
        $this->postJson('/api/v1/website-admin/safety/check', ['text' => ''], $h)->assertStatus(422);
    }

    private function setBrand($site, string $name): void
    {
        $svc = app(SiteService::class);
        $cfg = $svc->config($site);
        $cfg['brand']['name'] = $name;
        $cfg['info']['icp'] = '京ICP备12345678号';
        $svc->saveConfig($site, $this->tenantActor(5), $cfg);
    }
}
