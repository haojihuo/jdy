<?php

namespace Tests\Feature\SiteTemplate;

use App\Site\Config\ConfigValidator;
use App\Site\Models\Site;
use App\Site\SiteService;
use App\SiteAi\Draft\DraftStore;
use App\SiteTemplate\TemplateCatalog;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SiteCoreSupport;
use Tests\TestCase;

/** 模板接口（契约 74 §7）：列表、试看、换、换回、现成开通、AI 方案预览；权限、归属、冲突、限频 */
class TemplateApiTest extends TestCase
{
    use SiteCoreSupport, TemplateSupport;

    private const ROOT = '/api/v1/website/templates';

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePlatform();
        $this->fakeLibrary();
    }

    /** 开一个旧主题的站，放进有各种区块的内容 */
    private function siteWithContent(int $company = 101): array
    {
        [, $config] = $this->openSite($company);
        $demo = json_decode((string) file_get_contents(resource_path('themes/steel-ridge/demo.json')), true);
        $config = ['theme' => 'steady-blue', 'brand' => ['name' => '海川评价', 'primary' => '#123456', 'font' => 'serif'], 'header' => ['variant' => 'bar'] + $config['header'], 'pages' => $demo['pages'], 'nav' => $demo['nav']] + $config;
        $r = $this->saveConfig($config, $company);
        $r->assertOk();

        return [$r->json('data.site'), $r->json('data.config')];
    }

    private function call_(string $path, array $body = [], int $company = 101, int $user = 11)
    {
        return $this->postJson(self::ROOT.$path, $body, $this->gatewayHeaders($company, $user));
    }

    /** 去掉「样子」，只留内容 */
    private static function content(array $c): array
    {
        unset($c['theme'], $c['header']['variant'], $c['footer']['variant'], $c['brand']['primary'], $c['brand']['accent'], $c['brand']['font']);
        foreach ($c['pages'] as &$p) {
            foreach ($p['sections'] as &$s) {
                unset($s['variant']);
            }
        }

        return $c;
    }

    public function test_list_works_before_opening_a_site_and_puts_classic_last(): void
    {
        $r = $this->getJson(self::ROOT, $this->gatewayHeaders())->assertOk();
        $this->assertNull($r->json('data.current'));
        $this->assertNull($r->json('data.undo'));
        $items = $r->json('data.items');
        $this->assertSame(['clean-white', 'steady-blue', 'tech-dark'], array_column(array_slice($items, -3), 'key'));
        $this->assertSame([true, true, true], array_column(array_slice($items, -3), 'classic'));
        foreach (array_slice($items, 0, -3) as $t) {
            $this->assertFalse($t['classic']);
            $this->assertNotSame('', $t['group'].$t['scene']);
            $this->assertStringStartsWith('/site-preview/tpl/', $t['demo_url']);
        }
        $this->assertStringNotContainsString(base_path(), json_encode($items, JSON_UNESCAPED_SLASHES));
    }

    public function test_switch_and_undo_gives_back_exactly_the_same(): void
    {
        [$site, $config] = $this->siteWithContent();
        foreach ($this->offered() as $key) {
            $this->travel(61)->seconds();   // 每分钟换 10 次的上限另有用例
            $rev = (int) Site::query()->find($site['id'])->revision;
            $r = $this->call_("/{$key}/use", ['revision' => $rev, 'colors' => 'template'])->assertOk();
            $this->assertSame($key, $r->json('data.current'));
            $this->assertSame('steady-blue', $r->json('data.undo.key'));
            $now = app(SiteService::class)->config(Site::query()->find($site['id']));
            $this->assertEquals(self::content($config), self::content($now), $key.' 换模板动了内容');
            $this->assertArrayNotHasKey('primary', $now['brand']);

            $r = $this->call_('/undo', ['revision' => $r->json('data.revision')])->assertOk();
            $this->assertNull($r->json('data.undo'));
            $this->assertEquals($config, app(SiteService::class)->config(Site::query()->find($site['id'])), $key.' 换回以后不一样');
        }
    }

    public function test_keep_my_colors(): void
    {
        [$site] = $this->siteWithContent();
        $this->call_('/night-watch/use', ['colors' => 'mine'])->assertOk();
        $this->assertSame('#123456', app(SiteService::class)->config(Site::query()->find($site['id']))['brand']['primary']);
    }

    public function test_undo_keeps_words_edited_after_switching(): void
    {
        [$site] = $this->siteWithContent();
        $this->call_('/field-journal/use')->assertOk();
        $svc = app(SiteService::class);
        $c = $svc->config(Site::query()->find($site['id']));
        $c['pages'][0]['sections'][1]['props']['title'] = '换完又改过的标题';
        array_pop($c['pages'][0]['sections']);
        $n = count($c['pages'][0]['sections']);
        $this->saveConfig($c)->assertOk();
        $this->call_('/undo')->assertOk()->assertJsonPath('data.current', 'steady-blue');
        $c = $svc->config(Site::query()->find($site['id']));
        $this->assertSame('换完又改过的标题', $c['pages'][0]['sections'][1]['props']['title']);
        $this->assertCount($n, $c['pages'][0]['sections']);
        $this->assertSame('#123456', $c['brand']['primary']);
    }

    public function test_undo_can_go_back_step_by_step_and_then_stops(): void
    {
        $this->siteWithContent();
        $this->call_('/undo')->assertStatus(409)->assertJsonPath('code', 'SITE_TEMPLATE_NO_UNDO');
        $this->call_('/steel-ridge/use')->assertOk();
        $this->call_('/night-watch/use')->assertOk();
        $this->call_('/night-watch/use')->assertStatus(409)->assertJsonPath('code', 'SITE_TEMPLATE_SAME');
        $this->call_('/undo')->assertOk()->assertJsonPath('data.current', 'steel-ridge');
        $this->call_('/undo')->assertOk()->assertJsonPath('data.current', 'steady-blue');
        $this->call_('/undo')->assertStatus(409);
    }

    public function test_stale_revision_changes_nothing(): void
    {
        [$site, $config] = $this->siteWithContent();
        $this->call_('/steel-ridge/use', ['revision' => 1])->assertStatus(409)->assertJsonPath('code', 'SITE_REVISION_CONFLICT');
        $this->assertEquals($config, app(SiteService::class)->config(Site::query()->find($site['id'])));
        $this->assertSame(0, DB::table('site_template_switches')->count());
    }

    public function test_only_a_draft_changes_until_published(): void
    {
        [$site] = $this->siteWithContent();
        $before = Site::query()->find($site['id'])->only(['published_version_id', 'status']);
        $this->call_('/steel-ridge/use')->assertOk();
        $this->assertSame($before, Site::query()->find($site['id'])->only(['published_version_id', 'status']));
    }

    public function test_preview_shows_my_words_and_saves_nothing(): void
    {
        [$site, $config] = $this->siteWithContent();
        $r = $this->call_('/night-watch/preview')->assertOk();
        $this->assertNotEmpty($r->json('data.changes'));
        $html = $this->get($r->json('data.url'))->assertOk();
        $html->assertSee('t-night-watch', false)->assertSee('把钢板变成能扛事的零件');
        $this->assertStringContainsString('sandbox', (string) $html->headers->get('Content-Security-Policy'));
        $this->assertEquals($config, app(SiteService::class)->config(Site::query()->find($site['id'])));
    }

    public function test_employee_other_company_and_missing_gateway_are_refused(): void
    {
        $this->siteWithContent(101);
        [$other, $otherConfig] = $this->siteWithContent(102);
        foreach (['/steel-ridge/preview', '/steel-ridge/use', '/undo', '/steel-ridge/start', '/draft-preview'] as $path) {
            $this->call_($path, [], 101, 200)->assertStatus(403);                       // 普通员工
            $this->assertContains($this->postJson(self::ROOT.$path, [])->status(), [401, 403]);   // 没经过网关
        }
        // 请求里写别家的站点号、企业号没有用
        $this->call_('/steel-ridge/use', ['site_id' => $other['id'], 'company_id' => 102])->assertOk();
        $this->assertEquals($otherConfig, app(SiteService::class)->config(Site::query()->find($other['id'])));
        $this->call_('/undo', [], 102)->assertStatus(409);
    }

    public function test_unknown_offline_and_partner_themes_are_refused(): void
    {
        $this->siteWithContent();
        foreach (['no-such', 'pk1_x_1'] as $k) {
            $this->call_("/{$k}/use")->assertNotFound();
            $this->call_("/{$k}/preview")->assertNotFound();
            $this->get("/site-preview/tpl/{$k}/")->assertNotFound();
        }
        $this->call_('/steel-ridge/use', ['colors' => 'red'])->assertStatus(422);
    }

    public function test_plan_without_the_feature_can_look_but_not_switch(): void
    {
        $this->siteWithContent();
        $this->fakePlatform([], [], false, ['f_website' => 0]);
        $this->getJson(self::ROOT, $this->gatewayHeaders())->assertOk();
        $this->call_('/steel-ridge/use')->assertStatus(403)->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN');
        $this->call_('/undo')->assertStatus(403);
    }

    public function test_too_many_previews_and_switches_are_limited_per_company(): void
    {
        $this->siteWithContent();
        $codes = [];
        for ($i = 0; $i < 31; $i++) {
            $codes[] = $this->call_('/no-such/preview')->status();
        }
        $this->assertSame(429, end($codes));
        $this->assertNotContains(429, array_slice($codes, 0, 30));
        $this->siteWithContent(103);
        $this->call_('/no-such/preview', [], 103)->assertNotFound();   // 别家不受影响
        for ($i = 0; $i < 10; $i++) {
            $this->call_('/no-such/use')->assertNotFound();
        }
        $this->call_('/no-such/use')->assertStatus(429);
    }

    public function test_start_with_a_template_has_no_fake_company_details(): void
    {
        foreach ($this->offered() as $i => $key) {
            $cid = 300 + $i;
            $this->call_("/{$key}/start", ['name' => '安和检测'], $cid)->assertStatus(201)->assertJsonPath('data.current', $key)->assertJsonPath('data.undo', null);
            $c = app(SiteService::class)->config(Site::query()->where('company_id', $cid)->first());
            $json = json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $this->assertSame('安和检测', $c['brand']['name']);
            $this->assertStringNotContainsString('400-000-0000', $json);
            $this->assertStringNotContainsString('tel:', $json);
            $this->assertStringNotContainsString((string) json_decode((string) file_get_contents(resource_path("themes/{$key}/demo.json")), true)['brand']['name'], $json, $key);
            $this->call_("/{$key}/start", ['name' => '安和检测'], $cid)->assertStatus(409);
        }
        $this->call_('/steel-ridge/start', [], 399)->assertStatus(422);
    }

    public function test_sample_facts_cannot_be_published(): void
    {
        $this->call_('/steel-ridge/start', ['name' => '安和检测'])->assertStatus(201);
        $svc = app(SiteService::class);
        $site = Site::query()->where('company_id', 101)->first();
        $c = $svc->config($site);
        $c['info'] = ['company' => '安和检测', 'icp' => '津ICP备00000000号-1'];
        $this->saveConfig($c)->assertOk();
        $r = $this->publish()->assertStatus(422);
        $this->assertStringContainsString('示例内容', $r->getContent());
        // 换成自己的、删掉或隐藏以后就能发
        $c = $svc->config($site->refresh());
        foreach ($c['pages'] as &$p) {
            $p['sections'] = array_values(array_filter($p['sections'], fn ($s) => in_array($s['type'], ['hero', 'service_grid', 'cta', 'contact', 'stats'], true)));
            foreach ($p['sections'] as &$s) {
                if ($s['type'] === 'stats') {
                    $s['props']['items'] = [['value' => '3', 'unit' => '个', 'label' => '办公室'], ['value' => '11', 'unit' => '人', 'label' => '检测员']];
                }
                if ($s['type'] === 'service_grid') {
                    $s['props']['items'] = [['name' => '检测', 'desc' => '我们自己的服务说明']];
                }
            }
        }
        unset($p, $s);
        $c['nav'] = [['title' => '首页', 'link' => 'page:home']];
        array_walk_recursive($c, function (&$v): void {
            $v = is_string($v) && str_starts_with($v, 'page:home#') ? 'page:home' : $v;
        });
        $this->saveConfig($c)->assertOk();
        $this->assertStringNotContainsString('示例内容', $this->publish()->getContent());
    }

    public function test_sites_not_started_from_a_sample_are_never_blocked_by_it(): void
    {
        $this->siteWithContent();   // 内容碰巧和示例一样，但不是用示例开通的
        $this->assertStringNotContainsString('示例内容', $this->publish()->getContent());
    }

    public function test_ai_plan_preview_before_opening(): void
    {
        $drafts = app(DraftStore::class);
        $state = $drafts->create(101, 11, false);
        $demo = json_decode((string) file_get_contents(resource_path('themes/steel-ridge/demo.json')), true);
        $config = ['theme' => 'tech-dark', 'nav' => [['title' => '首页', 'link' => 'page:home']], 'pages' => [['key' => 'home', 'title' => '首页', 'path' => '', 'sections' => [$demo['pages'][0]['sections'][1]]]]];
        $drafts->put(['status' => 'done', 'plans' => [['key' => 'A', 'config' => $config]]] + $state);
        $r = $this->call_('/draft-preview', ['draft_id' => $state['id'], 'plan' => 'A'])->assertOk();
        $html = $this->get($r->json('data.url'))->assertOk()->getContent();
        $this->assertStringContainsString('重型结构件', $html);
        $this->assertStringContainsString('s-nav', $html);
        $this->assertStringContainsString('<footer', $html);
        $this->assertSame(0, Site::query()->count());
        $this->get(str_replace('/site-preview/', '/site-preview/', $r->json('data.url')).'_media/'.str_repeat('a', 32).'.jpg')->assertNotFound();
        // 别家拿这个编号、没有的方案、乱写的编号都不行
        $this->call_('/draft-preview', ['draft_id' => $state['id'], 'plan' => 'A'], 102)->assertNotFound();
        $this->call_('/draft-preview', ['draft_id' => $state['id'], 'plan' => 'B'])->assertNotFound();
        $this->call_('/draft-preview', ['draft_id' => 'x', 'plan' => 'A'])->assertStatus(422);
    }

    public function test_ai_plans_get_three_different_templates_and_keep_their_words(): void
    {
        $demo = json_decode((string) file_get_contents(resource_path('themes/steel-ridge/demo.json')), true);
        $config = ['theme' => 'steady-blue', 'brand' => ['name' => '海川', 'primary' => '#1F5FBF']] + $demo;
        $plans = array_map(fn ($k) => ['key' => $k, 'name' => '方案 '.$k, 'theme' => 'steady-blue', 'summary' => '', 'source' => 'ai', 'config' => $config], ['A', 'B', 'C']);
        $d = app(\App\SiteTemplate\TemplateDresser::class);
        $out = $d->dress($plans, ['industry' => 'manufacturing', 'business' => '生产机械设备', 'round' => 1]);
        $this->assertCount(3, array_unique(array_column($out, 'theme')));
        foreach ($out as $p) {
            $this->assertContains($p['theme'], $this->templates());
            $this->assertSame($p['theme'], $p['config']['theme']);
            $this->assertSame('ai', $p['source']);
            $this->assertEquals(self::content($config), self::content($p['config']));
            $this->assertSame([], app(\App\SiteAi\Validation\SiteConfigValidator::class)->validate($p['config']));
        }
        $this->assertSame($out, $d->dress($plans, ['industry' => 'manufacturing', 'business' => '生产机械设备', 'round' => 1]), '同样的输入结果一样');
    }

    /** 等换真实照片的几套：选择页没有、AI 不挑、直接调接口也用不了；示例页还能看 */
    public function test_templates_waiting_for_photos_are_not_offered(): void
    {
        $wait = TemplateCatalog::WAITING;
        $this->assertSame([], array_diff($wait, $this->templates()), '名单里写了没有的模板');
        $keys = array_column($this->getJson(self::ROOT, $this->gatewayHeaders())->assertOk()->json('data.items'), 'key');
        $this->assertSame([], array_values(array_intersect($wait, $keys)));
        $this->assertCount(count(app(TemplateCatalog::class)->all()) - count($wait), $keys);
        $this->call_('/'.$wait[0].'/start', ['name' => '安和'])->assertNotFound();
        $this->siteWithContent();
        $this->call_('/'.$wait[0].'/use')->assertNotFound();
        $this->call_('/'.$wait[1].'/preview')->assertNotFound();
        $this->assertSame('steady-blue', Site::query()->value('theme'));
        $this->get('/site-preview/tpl/'.$wait[0].'/')->assertOk();
        $demo = json_decode((string) file_get_contents(resource_path('themes/steel-ridge/demo.json')), true);
        $plans = array_map(fn ($k) => ['key' => $k, 'name' => $k, 'theme' => 'steady-blue', 'summary' => '', 'source' => 'ai', 'config' => ['theme' => 'steady-blue', 'brand' => ['name' => '海川']] + $demo], ['A', 'B', 'C']);
        foreach (['宠物医院', '汽车维修', '服装珠宝', '健身瑜伽', '装修家居', '环保检测'] as $b) {
            $this->assertSame([], array_values(array_intersect($wait, array_column(app(\App\SiteTemplate\TemplateDresser::class)->dress($plans, ['industry' => 'general', 'business' => $b]), 'theme'))), $b);
        }
    }

    public function test_pages_that_do_not_know_templates_never_get_them(): void
    {
        // 旧「风格」页和 AI 起稿挑主题：都看不到新模板
        $url = '/api/v1/website/catalog/themes';
        $this->assertSame([], array_intersect($this->templates(), array_column($this->getJson($url, $this->gatewayHeaders())->assertOk()->json('data.items'), 'key')));
        $v = app(\App\SiteAi\Validation\SiteConfigValidator::class);
        $this->assertSame([], array_intersect($this->templates(), $v->draftThemes()));
        $this->assertSame([], array_diff($this->templates(), $v->themes()), '已经在用新模板的官网，改写和校验不能报错');
        // 换上以后，列表里有且只有正在用的那一套
        $this->siteWithContent();
        $this->call_('/steel-ridge/use', ['revision' => (int) Site::query()->first()->revision, 'colors' => 'template'])->assertOk();
        $this->assertSame(['steel-ridge'], array_values(array_intersect($this->templates(), array_column($this->getJson($url, $this->gatewayHeaders())->json('data.items'), 'key'))));
        // 起稿：页面没要就不配模板
        $lib = app(\App\SiteAi\Draft\IndustryLibrary::class);
        $in = ['company' => '海川', 'industry' => 'manufacturing'];
        $this->assertFalse(\App\SiteAi\Draft\DraftInput::normalize($in, $lib)['templates']);
        $this->assertTrue(\App\SiteAi\Draft\DraftInput::normalize($in + ['templates' => true], $lib)['templates']);
    }

    public function test_demo_pages_are_public_and_sandboxed(): void
    {
        foreach (app(TemplateCatalog::class)->all() as $key => $t) {
            $r = $this->get("/site-preview/tpl/{$key}/")->assertOk();
            $this->assertStringContainsString('sandbox', (string) $r->headers->get('Content-Security-Policy'));
            $this->assertStringContainsString('noindex', (string) $r->headers->get('X-Robots-Tag'));
            $this->get("/site-preview/tpl/{$key}/about/")->assertOk();
        }
        $this->get('/site-preview/tpl/steel-ridge/nope/')->assertNotFound();
        $this->get('/site-preview/tpl/steel-ridge/..%2f..%2f.env')->assertNotFound();
    }

    public function test_every_default_variant_exists(): void
    {
        $this->assertNotNull(app(ConfigValidator::class));
        foreach (app(TemplateCatalog::class)->all() as $key => $t) {
            foreach ($t['defaults'] as $type => $variant) {
                $def = app(\App\Site\Catalog\SectionRegistry::class)->get($type);
                $this->assertContains($variant, $def['variants'] ?? [], "{$key} 的 defaults.{$type}");
            }
        }
    }
}
