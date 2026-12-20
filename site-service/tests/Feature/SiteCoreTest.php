<?php

namespace Tests\Feature;

use App\Site\Models\Site;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** S1：开站、配置、页面 / 区块 CRUD、发布 / 回滚 / 撤回、内容重渲、预览、统计 */
class SiteCoreTest extends TestCase
{
    use SiteCoreSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePlatform($this->rows(2));
    }

    public function test_open_site_once_per_company(): void
    {
        $this->getJson('/api/v1/website/site', $this->gatewayHeaders())->assertStatus(404)->assertJsonPath('code', 'SITE_NOT_FOUND');
        [$site, $config] = $this->openSite();
        $this->assertSame('site101', $site['slug']);
        $this->assertSame('draft', $site['status']);
        $this->assertSame('home', $config['pages'][0]['key']);
        $this->assertArrayHasKey('header', $config, '骨架应带导航栏');
        $this->assertArrayHasKey('footer', $config);
        $this->postJson('/api/v1/website/site', [], $this->gatewayHeaders())->assertStatus(409)->assertJsonPath('code', 'SITE_EXISTS');
        $this->getJson('/api/v1/website/site', $this->gatewayHeaders())->assertOk()->assertJsonPath('data.site.slug', 'site101');
    }

    public function test_save_config_validates_and_bumps_revision(): void
    {
        [$site, $config] = $this->openSite();
        $r = $this->saveConfig($this->richConfig($config))->assertOk();
        $this->assertSame(2, $r->json('data.site.revision'));
        $this->assertSame('about', $r->json('data.config.pages.1.path'));
        // 未知键、死链、坏区块
        $bad = $this->richConfig($config);
        $bad['evil'] = 1;
        $bad['nav'][] = ['title' => 'x', 'link' => 'page:nope'];
        $bad['pages'][0]['sections'][0]['type'] = 'no_such';
        $e = $this->saveConfig($bad)->assertStatus(422)->assertJsonPath('code', 'SITE_INVALID');
        $paths = array_column($e->json('data.errors'), 'path');
        $this->assertContains('evil', $paths);
        $this->assertTrue(collect($paths)->contains(fn ($p) => str_starts_with($p, 'pages[0].sections[0]')));
        // 乐观锁
        $this->putJson('/api/v1/website/site/config', ['config' => $this->richConfig($config), 'revision' => 1], $this->gatewayHeaders())
            ->assertStatus(409)->assertJsonPath('code', 'SITE_REVISION_CONFLICT');
    }

    public function test_page_and_section_crud(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $h = $this->gatewayHeaders();
        $this->postJson('/api/v1/website/pages', ['key' => 'news', 'title' => '新闻'], $h)->assertStatus(201)->assertJsonPath('data.page.path', 'news');
        $this->postJson('/api/v1/website/pages', ['key' => 'news', 'title' => '新闻'], $h)->assertStatus(409);
        $s = $this->postJson('/api/v1/website/pages/news/sections', ['type' => 's1_probe', 'props' => ['title' => 'A']], $h)->assertStatus(201);
        $id = $s->json('data.section.id');
        $this->patchJson("/api/v1/website/pages/news/sections/{$id}", ['props' => ['title' => 'B']], $h)->assertOk()->assertJsonPath('data.section.props.title', 'B');
        $s2 = $this->postJson('/api/v1/website/pages/news/sections', ['type' => 's1_probe', 'after' => null], $h)->assertStatus(201)->json('data.section.id');
        $this->putJson('/api/v1/website/pages/news/sections-order', ['ids' => [$id, $s2]], $h)->assertOk();
        $this->getJson('/api/v1/website/pages', $h)->assertOk()->assertJsonPath('data.items.2.sections.0.id', $id);
        $this->deleteJson("/api/v1/website/pages/news/sections/{$s2}", [], $h)->assertOk();
        $this->patchJson('/api/v1/website/pages/news', ['title' => '资讯'], $h)->assertOk()->assertJsonPath('data.page.title', '资讯');
        $this->putJson('/api/v1/website/pages-order', ['keys' => ['home', 'news', 'about']], $h)->assertOk();
        $this->deleteJson('/api/v1/website/pages/home', [], $h)->assertStatus(422);
        // 删页面顺手删掉指向它的导航
        // 还有区块链到它：不让删（死链），先改掉再删
        $this->deleteJson('/api/v1/website/pages/about', [], $h)->assertStatus(422)->assertJsonPath('data.errors.0.code', 'dead_link');
        $this->patchJson('/api/v1/website/pages/home/sections/p1', ['props' => ['title' => '首页探针', 'link' => 'page:news']], $h)->assertOk();
        $this->deleteJson('/api/v1/website/pages/about', [], $h)->assertOk();
        $nav = $this->getJson('/api/v1/website/site', $h)->json('data.config.nav');
        $this->assertSame(['page:home'], array_column($nav, 'link'));
        // 站点级区块不能放进页面
        $this->postJson('/api/v1/website/pages/news/sections', ['type' => 'nav'], $h)->assertStatus(422);
    }

    public function test_publish_writes_static_files_with_relative_links(): void
    {
        [$site, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->getJson('/api/v1/website/publish/check', $this->gatewayHeaders())->assertOk()->assertJsonPath('data.ok', true);
        $this->publish()->assertStatus(201)->assertJsonPath('data.version.version', 1)->assertJsonPath('data.site.live', true);
        $live = $this->live('site101');
        $this->assertTrue(is_link($live));
        $home = file_get_contents($live.'/index.html');
        $about = file_get_contents($live.'/about/index.html');
        // 路径模式 base path：站内链接全是相对的
        $this->assertStringContainsString('href="./about/"', $home);
        $this->assertStringContainsString('href="../#sec-p1"', $about);
        $this->assertStringContainsString('href="../_assets/site.css?v=', $about);
        $this->assertStringNotContainsString('href="/site/', $home);
        // 数据源条目 + 详情页
        $this->assertStringContainsString('新闻1', $home);
        $this->assertStringContainsString('href="./item/r1/"', $home);
        $this->assertFileExists($live.'/item/r1/index.html');
        $this->assertStringContainsString('正文1', file_get_contents($live.'/item/r1/index.html'));
        // 公共脚本抽成外链，页面里没有内联脚本
        $this->assertDoesNotMatchRegularExpression('#<script(?![^>]*\bsrc=)[^>]*>#i', $home);
        $this->assertFileExists($live.'/_assets/site.css');
        $this->assertFileExists($live.'/_assets/site.js');
        $this->assertCount(1, glob($live.'/_assets/inline-*.js'));
        // 版本列表
        $this->getJson('/api/v1/website/versions', $this->gatewayHeaders())->assertOk()->assertJsonPath('data.items.0.status', 'live');
    }

    public function test_rollback_and_unpublish(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->publish()->assertStatus(201);
        $c2 = $this->richConfig($config);
        $c2['pages'][1]['sections'][0]['props']['title'] = '第二版';
        $this->saveConfig($c2)->assertOk();
        $this->publish()->assertStatus(201)->assertJsonPath('data.version.version', 2);
        $live = $this->live('site101');
        $this->assertStringContainsString('第二版', file_get_contents($live.'/about/index.html'));
        $this->postJson('/api/v1/website/versions/1/rollback', [], $this->gatewayHeaders())->assertOk();
        $this->assertStringContainsString('关于探针', file_get_contents($live.'/about/index.html'));
        $this->postJson('/api/v1/website/versions/9/rollback', [], $this->gatewayHeaders())->assertStatus(404);
        // 撤回：公开访问立即失效
        $this->postJson('/api/v1/website/unpublish', [], $this->gatewayHeaders())->assertOk()->assertJsonPath('data.site.live', false);
        $this->assertFalse(file_exists($live));
        $this->get('/site-api/v1/fallback?slug=site101&path=')->assertStatus(404);
    }

    /** S4 报过：https 外链 / https 图片曾让 Formats 正则报 Unknown modifier，整个保存抛异常 */
    public function test_https_link_and_image_save_and_render(): void
    {
        [, $config] = $this->openSite();
        $c = $this->richConfig($config);
        $c['pages'][1]['sections'][0]['props']['link'] = 'https://example.com/a?b=1#c';
        $c['pages'][1]['sections'][0]['props']['image'] = 'https://cdn.example.com/a.png';
        $c['pages'][1]['sections'][0]['props']['body'] = '<p><a href="https://example.com/x">外链</a><img src="https://cdn.example.com/b.png"></p>';
        $this->saveConfig($c)->assertOk();
        $this->publish()->assertStatus(201);
        $html = file_get_contents($this->live('site101').'/about/index.html');
        $this->assertStringContainsString('href="https://example.com/a?b=1#c"', $html);
        $this->assertStringContainsString('https://cdn.example.com/a.png', $html);
        $c['pages'][1]['sections'][0]['props']['image'] = 'http://cdn.example.com/a.png';
        $this->saveConfig($c)->assertStatus(422);
    }

    public function test_content_refresh_rerenders_changed_pages_only(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->publish()->assertStatus(201);
        $live = $this->live('site101');
        $aboutBefore = filemtime($live.'/about/index.html');
        $this->artisan('site:tick')->assertSuccessful();
        $this->assertStringNotContainsString('新闻3', file_get_contents($live.'/index.html'));
        // 表单里多了一条
        $this->fakePlatform($this->rows(3));
        $this->artisan('site:tick')->assertSuccessful();
        $this->assertStringContainsString('新闻3', file_get_contents($live.'/index.html'));
        $this->assertFileExists($live.'/item/r3/index.html');
        clearstatcache();
        $this->assertSame($aboutBefore, filemtime($live.'/about/index.html'));
        // 表单读不到：保留原文件
        $this->fakePlatform([], [], true);
        $this->artisan('site:tick')->assertSuccessful();
        $this->assertStringContainsString('新闻3', file_get_contents($live.'/index.html'));
    }

    public function test_preview_token_serves_sandboxed_html(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $r = $this->postJson('/api/v1/website/preview', ['page' => 'about'], $this->gatewayHeaders())->assertOk();
        $url = $r->json('data.url');
        $this->assertMatchesRegularExpression('#^/site-preview/[a-f0-9]{64}/about/$#', $url);
        $p = $this->get($url)->assertOk();
        $this->assertStringContainsString('sandbox', $p->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString('noindex', $p->headers->get('X-Robots-Tag'));
        $this->assertStringContainsString('关于探针', $p->getContent());
        $this->get('/site-preview/'.str_repeat('a', 64).'/')->assertStatus(404);
        // 未保存的草稿也能预览
        $draft = $this->richConfig($config);
        $draft['pages'][0]['sections'][0]['props']['title'] = '没保存的标题';
        $u2 = $this->postJson('/api/v1/website/preview', ['config' => $draft], $this->gatewayHeaders())->assertOk()->json('data.url');
        $this->assertStringContainsString('没保存的标题', $this->get($u2)->getContent());
        $this->getJson('/api/v1/website/preview/html?page=home', $this->gatewayHeaders())->assertOk()->assertHeader('Content-Security-Policy', \App\Http\Controllers\PreviewController::CSP);
    }

    public function test_slug_rules_and_redirect(): void
    {
        [, $config] = $this->openSite();
        $h = $this->gatewayHeaders();
        foreach (['ab', 'Bad_Slug', '-abc', 'admin', 'www', 'abc--d', 'xn--abc'] as $bad) {
            $this->getJson('/api/v1/website/slug-check?slug='.urlencode($bad), $h)->assertOk()->assertJsonPath('data.available', false);
        }
        $this->openSite(102, 11, ['slug' => 'taken-one']);
        $this->getJson('/api/v1/website/slug-check?slug=taken-one', $h)->assertJsonPath('data.available', false);
        $this->patchJson('/api/v1/website/site/slug', ['slug' => 'taken-one'], $h)->assertStatus(422);
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->publish()->assertStatus(201);
        $this->patchJson('/api/v1/website/site/slug', ['slug' => 'haichuan'], $h)->assertOk()->assertJsonPath('data.site.slug', 'haichuan');
        $this->assertTrue(is_link($this->live('haichuan')));
        $this->assertFalse(file_exists($this->live('site101')));
        // 旧地址 301 一个月；别人 30 天内不能用旧名
        $this->get('/site-api/v1/fallback?path=about/&slug=site101')->assertStatus(301)->assertHeader('Location', 'http://example.test/site/haichuan/about/');
        $this->getJson('/api/v1/website/slug-check?slug=site101', $this->gatewayHeaders(102))->assertJsonPath('data.available', false);
    }

    public function test_assets_upload_and_reference(): void
    {
        [, $config] = $this->openSite();
        $img = imagecreatetruecolor(1200, 600);
        ob_start();
        imagepng($img);
        $png = (string) ob_get_clean();
        $file = \Illuminate\Http\UploadedFile::fake()->createWithContent('logo.png', $png);
        $r = $this->post('/api/v1/website/assets', ['file' => $file], $this->gatewayHeaders())->assertStatus(201);
        $ref = $r->json('data.asset.ref');
        $this->assertSame('image', $r->json('data.asset.kind'));
        // svg / 伪装成图片的脚本 不收
        $svg = \Illuminate\Http\UploadedFile::fake()->createWithContent('x.png', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $this->post('/api/v1/website/assets', ['file' => $svg], $this->gatewayHeaders())->assertStatus(422);
        $c = $this->richConfig($config);
        $c['pages'][0]['sections'][0]['props']['image'] = $ref;
        $this->saveConfig($c)->assertOk();
        // 别家企业的素材号不认
        [, $c2] = $this->openSite(102);
        $other = $this->richConfig($c2);
        $other['pages'][0]['sections'][0]['props']['image'] = $ref;
        $this->saveConfig($other, 102)->assertStatus(422);
        $this->publish()->assertStatus(201);
        $live = $this->live('site101');
        $this->assertMatchesRegularExpression('#src="\./_media/[a-f0-9]{32}\.png"#', file_get_contents($live.'/index.html'));
        $this->assertCount(1, glob($live.'/_media/*.png'));
        $this->assertNotEmpty(glob($live.'/_media/*-480.webp'));
    }

    public function test_visits_and_stats(): void
    {
        [, $config] = $this->openSite();
        $this->saveConfig($this->richConfig($config))->assertOk();
        $this->publish()->assertStatus(201);
        $key = Site::query()->value('public_key');
        $this->postJson("/site-api/v1/s/{$key}/visit", ['p' => 'home'])->assertStatus(204);
        $this->postJson("/site-api/v1/s/{$key}/visit", ['p' => 'home'])->assertStatus(204);
        $this->postJson("/site-api/v1/s/{$key}/visit", ['p' => 'about'])->assertStatus(204);
        $row = DB::table('site_visits')->where('page_key', 'home')->first();
        $this->assertSame(2, (int) $row->pv);
        $this->assertSame(1, (int) $row->uv);
        $this->getJson('/api/v1/website/stats?days=7', $this->gatewayHeaders())->assertOk()->assertJsonPath('data.pv', 3);
        $this->getJson('/api/v1/website/overview', $this->gatewayHeaders())->assertOk()->assertJsonPath('data.visits_7d.pv', 3);
    }

    public function test_catalog_lists_s2_sections_and_themes(): void
    {
        $h = $this->gatewayHeaders();
        $types = array_column($this->getJson('/api/v1/website/catalog/sections', $h)->assertOk()->json('data.items'), 'type');
        foreach (['nav', 'footer', 'hero', 'news_list', 'lead_form', 's1_probe'] as $t) {
            $this->assertContains($t, $types);
        }
        $themes = array_column($this->getJson('/api/v1/website/catalog/themes', $h)->assertOk()->json('data.items'), 'key');
        $this->assertContains('steady-blue', $themes);
    }

    public function test_every_theme_and_section_renders_in_preview(): void
    {
        [$site] = $this->openSite();
        $model = Site::query()->find($site['id']);
        $renderer = app(\App\Site\Render\Renderer::class);
        $reg = app(\App\Site\Catalog\SectionRegistry::class);
        $sections = [];
        $n = 0;
        foreach ($reg->all() as $type => $def) {
            if ($def['site_level']) {
                continue;
            }
            foreach ($def['variants'] as $v) {
                $sections[] = ['id' => 'x'.(++$n), 'type' => $type, 'variant' => $v, 'visible' => true, 'props' => (array) ($def['fixture']['props'] ?? [])];
            }
        }
        foreach (app(\App\Site\Catalog\ThemeRegistry::class)->all() as $key => $t) {
            $cfg = app(\App\Site\SiteService::class)->skeleton($key, '测试');
            $cfg['pages'][0]['sections'] = $sections;
            $html = $renderer->renderPage($model, $cfg, 'home', ['mode' => 'gallery', 'strict' => true]);
            $this->assertStringContainsString('</html>', $html, $key);
        }
    }

    public function test_template_lint_passes(): void
    {
        $this->artisan('site:lint')->assertSuccessful();
    }
}
