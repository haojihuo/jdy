<?php

namespace Tests\Feature\SiteTemplate;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\Site\Config\ConfigValidator;
use App\Site\Models\Site;
use App\Site\Render\AssetBundle;
use App\Site\Render\Renderer;
use App\SiteTemplate\DemoSite;
use Tests\TestCase;

/** 官网模板（契约 74 §10）：每套模板 × 每种变体、没有图、带脚本的内容，都要能渲染且转义；旧主题不带新东西 */
class TemplateRenderTest extends TestCase
{
    use TemplateSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeLibrary();
    }

    /** 客户换主色：压在上面的字跟着变深变浅；旧主题的样式不多一个字 */
    public function test_text_on_the_customers_color_stays_readable(): void
    {
        [$on, $text] = \App\Site\Render\Contrast::pair('#ffe566', '#ffffff');
        $this->assertSame('#111418', $on);
        $rgb = fn (string $h): array => array_map('hexdec', str_split(ltrim($h, '#'), 2));
        $this->assertGreaterThanOrEqual(4.5, \App\Site\Render\Contrast::ratio($rgb($text), [255, 255, 255]));
        $this->assertSame('#fff', \App\Site\Render\Contrast::pair('#123456', '#fff')[0]);
        [, $text] = \App\Site\Render\Contrast::pair('#123456', '#070c17');
        $this->assertGreaterThanOrEqual(4.5, \App\Site\Render\Contrast::ratio($rgb($text), $rgb('#070c17')));

        $demo = app(\App\SiteTemplate\DemoSite::class);
        $bundle = app(\App\Site\Render\AssetBundle::class);
        foreach (['steel-ridge' => true, 'steady-blue' => false] as $key => $has) {
            $config = $demo->config($key, 'steel-ridge');
            $config['brand']['primary'] = '#ffe566';
            $css = $bundle->build($demo->site($key), $config)['css'];
            $this->assertStringContainsString($has ? '--p:#ffe566;--on-p:#111418;--pt:' : ':root{--p:#ffe566', $css);
            $has || $this->assertStringNotContainsString('--on-p:#111418', $css);
        }
    }

    private function raw(string $key): array
    {
        return json_decode((string) file_get_contents(resource_path("themes/{$key}/demo.json")), true);
    }

    /** @return array{css: string, js: string, html: string} */
    private function render(string $theme, array $raw): array
    {
        $config = app(ConfigValidator::class)->validate(['theme' => $theme] + $raw);
        $site = new Site(['company_id' => 0, 'slug' => 't', 'public_key' => 'demo', 'theme' => $theme, 'settings' => [], 'status' => 'draft']);
        $b = app(AssetBundle::class)->build($site, $config);
        $html = '';
        foreach ($config['pages'] as $p) {
            $one = app(Renderer::class)->renderPage($site, $config, $p['key'], ['mode' => 'publish', 'asset_version' => $b['version'], 'strict' => true]);
            $this->assertSame(1, substr_count($one, '<h1'), "{$theme} {$p['key']} 每页只能有一个 h1");
            $html .= $one;
        }

        return ['css' => $b['css'], 'js' => $b['js'], 'html' => $html];
    }

    private function walk(array $a, callable $f): array
    {
        foreach ($a as $k => $v) {
            $a[$k] = is_array($v) ? $this->walk($v, $f) : $f($k, $v);
        }

        return $a;
    }

    public function test_every_template_has_demo_and_filters(): void
    {
        $this->assertNotEmpty($this->templates());
        foreach ($this->templates() as $key) {
            $t = app(ThemeRegistry::class)->get($key);
            $this->assertSame('platform', $t['owner']);
            $this->assertNotSame('', $t['scene']);
            $this->assertNotEmpty($t['styles']);
            $this->assertNotEmpty(app(DemoSite::class)->config($key)['pages']);
        }
    }

    public function test_every_variant_renders(): void
    {
        foreach ($this->templates() as $key) {
            $raw = $this->raw($key);
            foreach ($raw['pages'][0]['sections'] as $i => $sec) {
                foreach (array_keys(app(SectionRegistry::class)->get($sec['type'])['variant_files']) as $variant) {
                    $c = $raw;
                    $c['pages'][0]['sections'][$i]['variant'] = $variant;
                    $this->assertStringContainsString('</html>', $this->render($key, $c)['html'], "{$key} {$sec['type']}:{$variant}");
                }
            }
        }
    }

    public function test_no_image_shows_pattern_instead(): void
    {
        foreach ($this->templates() as $key) {
            $html = $this->render($key, $this->walk($this->raw($key), fn ($k, $v) => in_array($k, ['image', 'background_image'], true) ? '' : $v))['html'];
            $this->assertDoesNotMatchRegularExpression('/<img[^>]+src=""/', $html, $key);
            if (str_contains((string) json_encode($this->raw($key)['pages'][0]['sections'][0]), 'lib:')) {   // 首屏带照片的要有图案顶上；有的模板没图就只排文字
                $this->assertStringContainsString('k-ph', $html);
            }
            $this->assertStringNotContainsString('/site-library/', $html);
        }
    }

    public function test_customer_text_is_escaped(): void
    {
        $keys = ['title', 'subtitle', 'intro', 'desc', 'name', 'label', 'summary', 'client', 'tag', 'text', 'category', 'image_alt', 'about'];
        foreach ($this->templates() as $key) {
            $html = $this->render($key, $this->walk($this->raw($key), fn ($k, $v) => match (true) {
                in_array($k, $keys, true) => '"><script>x',
                in_array($k, ['value', 'unit', 'year'], true) => '"><b>x',
                $k === 'body' => '<p onclick="x()">a</p><script>alert(2)</script><img src=x onerror=alert(3)>',
                default => $v,
            }))['html'];
            $this->assertStringContainsString('&lt;script&gt;x', $html);
            $this->assertDoesNotMatchRegularExpression('/<script>x|"><b>x|<script>alert|onerror=|onclick=/', $html, $key);
        }
    }

    public function test_switching_template_keeps_every_word(): void
    {
        $from = $this->templates()[0];
        $raw = $this->raw($from);
        $words = [];
        $this->walk($raw['pages'], function ($k, $v) use (&$words) {
            if (in_array($k, ['title', 'name', 'desc', 'label', 'subtitle'], true) && $v !== '' && $v !== '首页') {
                $words[] = $v;
            }

            return $v;
        });
        foreach (array_keys(app(ThemeRegistry::class)->all()) as $key) {
            $html = $this->render($key, $raw)['html'];
            foreach ($words as $w) {
                $this->assertStringContainsString(e($w), $html, "换成 {$key} 后少了「{$w}」");
            }
        }
    }

    /** 一条内容都没有的列表区块：发布后整块不显示（锚点还在），编辑时有提示；写了介绍的不藏；整页只有它时不藏；旧主题不变 */
    public function test_empty_lists_do_not_leave_a_lonely_title(): void
    {
        $title = '空空的案例标题';
        $sec = fn (array $p = []) => ['id' => 'emptycases', 'type' => 'case_wall', 'variant' => 'grid', 'visible' => true, 'props' => ['title' => $title, 'items' => []] + $p];
        $run = function (string $theme, array $sections, string $mode = 'publish'): string {
            $raw = $this->raw($this->templates()[0]);
            $raw['pages'][0]['sections'] = $sections;
            $config = app(ConfigValidator::class)->validate(['theme' => $theme] + $raw);
            $site = new Site(['company_id' => 0, 'slug' => 't', 'public_key' => 'demo', 'theme' => $theme, 'settings' => [], 'status' => 'draft']);

            return app(Renderer::class)->renderPage($site, $config, $config['pages'][0]['key'], ['mode' => $mode, 'asset_version' => 'x', 'strict' => true]);
        };
        $hero = array_values(array_filter($this->raw($this->templates()[0])['pages'][0]['sections'], fn ($s) => $s['type'] === 'hero'));
        foreach ($this->templates() as $k) {
            $html = $run($k, [...$hero, $sec()]);
            $this->assertStringNotContainsString($title, $html, "{$k} 空案例还剩标题");
            $this->assertStringContainsString('id="sec-emptycases"', $html, "{$k} 锚点没了");
            $this->assertStringContainsString('还没有内容，发布后不显示', $run($k, [...$hero, $sec()], 'preview'), $k);
            $this->assertStringContainsString($title, $run($k, [...$hero, $sec(['intro' => '正在整理'])]), "{$k} 客户写了介绍，不能藏");
            $this->assertStringContainsString($title, $run($k, [$sec()]), "{$k} 整页只有这一块，不能藏成空白页");
        }
        foreach (['steady-blue', 'tech-dark', 'clean-white'] as $k) {
            $this->assertStringContainsString($title, $run($k, [...$hero, $sec()]), "旧主题 {$k} 不能变");
        }
    }

    public function test_old_themes_get_nothing_new(): void
    {
        $raw = $this->raw($this->templates()[0]);
        foreach (['steady-blue', 'tech-dark', 'clean-white'] as $key) {
            $r = $this->render($key, $raw);
            $this->assertStringNotContainsString('data-rv', $r['html'].$r['js']);
            $this->assertStringNotContainsString('-pc1280.', $r['html']);
        }
    }
}
