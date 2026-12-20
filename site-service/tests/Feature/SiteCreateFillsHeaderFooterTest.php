<?php

namespace Tests\Feature;

use Tests\TestCase;

/** SITE1（2026-12-18）：用 AI 起稿方案（不带 header / footer）开通新站时，按主题骨架补导航栏和页脚 */
class SiteCreateFillsHeaderFooterTest extends TestCase
{
    use SiteCoreSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePlatform($this->rows(2));
    }

    private function aiLikeConfig(): array
    {
        return [
            'schema' => 1,
            'theme' => 'steady-blue',
            'brand' => ['name' => '测试精工'],
            'nav' => [['title' => '首页', 'link' => 'page:home'], ['title' => '联系我们', 'link' => 'page:contact']],
            'info' => ['company' => '测试精工', 'phone' => '0574-0000 0000'],
            'seo' => [],
            'pages' => [
                ['key' => 'home', 'title' => '首页', 'path' => '', 'sections' => []],
                ['key' => 'contact', 'title' => '联系我们', 'path' => 'contact', 'sections' => []],
            ],
        ];
    }

    public function test_ai_plan_without_header_footer_gets_skeleton_ones(): void
    {
        [$site, $config] = $this->openSite(101, 11, ['config' => $this->aiLikeConfig()]);
        $this->assertSame('draft', $site['status']);
        $this->assertIsArray($config['header'] ?? null, '应补上导航栏');
        $this->assertIsArray($config['footer'] ?? null, '应补上页脚');
        $this->assertSame('测试精工', $config['brand']['name']);
        $this->assertCount(2, $config['pages']);
    }

    public function test_explicit_null_header_is_kept(): void
    {
        $c = $this->aiLikeConfig();
        $c['header'] = null;
        [, $config] = $this->openSite(102, 12, ['config' => $c]);
        $this->assertEmpty($config['header'] ?? null, '显式 null 不补');
        $this->assertIsArray($config['footer'] ?? null);
    }

    public function test_published_ai_site_has_footer_with_icp(): void
    {
        $c = $this->aiLikeConfig();
        $c['info']['icp'] = '浙ICP备00000000号-1';
        [$site] = $this->openSite(103, 13, ['config' => $c]);
        $this->publish(103, 13)->assertStatus(201);
        $html = (string) file_get_contents($this->live($site['slug']).'/index.html');
        $this->assertStringContainsString('浙ICP备00000000号-1', $html);
        $this->assertStringContainsString('联系我们', $html);
    }
}
