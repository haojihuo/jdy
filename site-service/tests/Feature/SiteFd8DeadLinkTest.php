<?php

namespace Tests\Feature;

use App\Site\Catalog\SectionRegistry;
use Tests\TestCase;

/** FD8 E09 P1-1：链到不存在页面只告警不阻断整站保存；区块示例链接只用常见栏目页 */
class SiteFd8DeadLinkTest extends TestCase
{
    use SiteCoreSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePlatform($this->rows(2));
    }

    public function test_dead_link_saves_and_publish_check_only_warns(): void
    {
        [, $config] = $this->openSite();
        $c = $this->richConfig($config);
        $c['nav'][] = ['title' => 'x', 'link' => 'page:nope'];
        $this->saveConfig($c)->assertOk();

        $chk = $this->getJson('/api/v1/website/publish/check', $this->gatewayHeaders())->assertOk();
        $this->assertTrue($chk->json('data.ok'), '死链只告警，不挡发布');
        $dead = collect($chk->json('data.problems'))->firstWhere('code', 'dead_link');
        $this->assertNotNull($dead);
        $this->assertSame('warn', $dead['level']);
        $this->publish()->assertStatus(201);
    }

    public function test_add_service_grid_with_defaults_keeps_site_saveable(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $h = $this->gatewayHeaders();
        // 页面里没有 services 页：默认条目链接是死链，但区块照样加得上，后面再加区块也不受影响
        $this->postJson('/api/v1/website/pages/home/sections', ['type' => 'service_grid'], $h)->assertStatus(201);
        $this->postJson('/api/v1/website/pages/home/sections', ['type' => 'cta'], $h)->assertStatus(201);
        $site = $this->getJson('/api/v1/website/site', $h)->assertOk()->json('data.config');
        $this->saveConfig($site)->assertOk();
    }

    public function test_fixture_links_only_use_common_column_pages(): void
    {
        $allowed = ['home', 'about', 'services', 'cases', 'disclosure', 'news', 'qualification', 'jobs', 'downloads', 'contact'];
        $reg = app(SectionRegistry::class);
        foreach (glob(base_path('resources/sections/*/fixture.json')) as $f) {
            preg_match_all('/page:([a-z][a-z0-9-]{0,31})/', (string) file_get_contents($f), $m);
            foreach ($m[1] as $k) {
                $this->assertContains($k, $allowed, basename(dirname($f)).' 的示例链接指向非常见栏目页 '.$k);
            }
        }
        $this->assertNotNull($reg->get('service_grid'));
    }

    /** E09 P1-2：概览给每日明细 + 累计留言 */
    public function test_overview_has_daily_visits_and_leads_total(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->publish()->assertStatus(201);
        $key = \App\Site\Models\Site::query()->value('public_key');
        $this->postJson("/site-api/v1/s/{$key}/visit", ['p' => 'home'])->assertStatus(204);
        $this->postJson("/site-api/v1/s/{$key}/visit", ['p' => 'about'])->assertStatus(204);
        $o = $this->getJson('/api/v1/website/overview', $this->gatewayHeaders())->assertOk();
        $this->assertSame(2, $o->json('data.visits_7d.pv'));
        $this->assertCount(7, $o->json('data.visits'));
        $this->assertSame(2, $o->json('data.visits.6.pv'));
        $this->assertSame(0, $o->json('data.leads_total'));
    }
}
