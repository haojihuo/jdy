<?php

namespace Tests\Feature;

use Tests\Feature\SiteAiKit\SiteAiTesting;
use Tests\TestCase;

/**
 * S4 区块改写与 SEO：只换文字、结构与图片链接不动、扣 2 点、失败不扣、额度不够 402。
 */
class SiteAiRewriteTest extends TestCase
{
    use SiteAiTesting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siteAiSetUp();
    }

    private function props(): array
    {
        return ['title' => '我们的服务', 'subtitle' => '覆盖全周期', 'columns' => 4, 'items' => [
            ['icon' => 'shield', 'name' => '安全评价', 'desc' => '帮助企业识别风险。', 'link' => 'page:services'],
            ['icon' => 'flask', 'name' => '职业卫生检测', 'desc' => '定期检测。', 'image' => 'asset:5'],
        ]];
    }

    public function test_rewrite_changes_only_text_and_charges_2(): void
    {
        $ai = ['__tool' => 'submit_section_props', 'props' => ['title' => '专业技术服务', 'subtitle' => '贯穿建设项目全周期', 'columns' => 2, 'items' => [
            ['icon' => 'bolt', 'name' => '安全评价服务', 'desc' => '系统识别风险，提出可落实的措施。', 'link' => 'https://evil.example'],
            ['icon' => 'flask', 'name' => '职业卫生检测', 'desc' => '按规范开展定期检测。', 'image' => 'https://evil.example/x.png'],
            ['name' => '多出来的一项', 'desc' => '不该出现'],
        ]]];
        $this->fakeAi([$ai]);
        $r = $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'service_grid', 'props' => $this->props(), 'mode' => 'professional', 'context' => ['company' => '海川']], $this->aiHeaders())->assertOk();
        $p = $r->json('data.props');
        $this->assertSame('专业技术服务', $p['title']);
        $this->assertSame(4, $p['columns'], '数字不改');
        $this->assertCount(2, $p['items'], '项数不变');
        $this->assertSame('shield', $p['items'][0]['icon'], '选项不改');
        $this->assertSame('page:services', $p['items'][0]['link'], '链接不改');
        $this->assertSame('asset:5', $p['items'][1]['image'], '图片不改');
        $this->assertSame('系统识别风险，提出可落实的措施。', $p['items'][0]['desc']);
        $this->assertContains('title', $r->json('data.changed'));
        $charges = $this->charges();
        $this->assertCount(1, $charges);
        $this->assertSame(2000, (int) $charges[0]['prompt_tokens']);
        $this->assertSame('site_ai_rewrite', $charges[0]['ref_type']);
    }

    public function test_custom_mode_needs_instruction(): void
    {
        $this->fakeAi([]);
        $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'service_grid', 'props' => $this->props(), 'mode' => 'custom'], $this->aiHeaders())->assertStatus(422);
    }

    public function test_rewrite_fails_twice_no_charge(): void
    {
        $tooLong = ['__tool' => 'submit_section_props', 'props' => ['title' => str_repeat('长', 300)]];
        $same = ['__tool' => 'submit_section_props', 'props' => $this->props()];
        $this->fakeAi([500, $same, $same]);
        $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'service_grid', 'props' => $this->props(), 'mode' => 'concise'], $this->aiHeaders())
            ->assertStatus(422)->assertJsonPath('code', 'SITE_AI_FAILED');
        $this->assertCount(0, $this->charges());
        $this->assertIsArray($tooLong);
    }

    public function test_overlong_text_is_truncated_to_schema(): void
    {
        $this->fakeAi([['__tool' => 'submit_section_props', 'props' => ['title' => str_repeat('长', 300)] + $this->props()]]);
        $p = $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'service_grid', 'props' => $this->props(), 'mode' => 'concise'], $this->aiHeaders())->assertOk()->json('data.props');
        $this->assertLessThanOrEqual(40, mb_strlen($p['title']));
    }

    public function test_rewrite_quota_402(): void
    {
        $this->fakeAi([['__tool' => 'submit_section_props', 'props' => $this->props()]], 1.0);
        $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'service_grid', 'props' => $this->props(), 'mode' => 'concise'], $this->aiHeaders())
            ->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED');
        $this->assertSame(0, $this->llmCalls);
    }

    public function test_unknown_section_and_no_text(): void
    {
        $this->fakeAi([]);
        $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'evil', 'props' => ['title' => 'x'], 'mode' => 'concise'], $this->aiHeaders())->assertStatus(422)->assertJsonPath('code', 'SITE_AI_UNKNOWN_SECTION');
        $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'case_wall', 'props' => ['limit' => 6], 'mode' => 'concise'], $this->aiHeaders())->assertStatus(422)->assertJsonPath('code', 'SITE_AI_NOTHING_TO_REWRITE');
    }

    public function test_seo_generation_charges_2_and_truncates(): void
    {
        $this->fakeAi([['__tool' => 'submit_seo', 'title' => '海川安全评价 - 天津安全评价与职业卫生检测', 'keywords' => '安全评价，职业卫生、天津', 'description' => str_repeat('描述', 150).'<b>x</b>']]);
        $config = ['brand' => ['name' => '海川'], 'pages' => [['key' => 'home', 'title' => '首页', 'sections' => [['id' => 's1', 'type' => 'hero', 'variant' => 'single', 'props' => ['slides' => [['title' => '专业评价 守护安全']]]]]]]];
        $d = $this->postJson('/api/v1/website/ai/seo', ['config' => $config, 'page' => 'home'], $this->aiHeaders())->assertOk()->json('data');
        $this->assertSame('安全评价,职业卫生,天津', $d['seo']['keywords']);
        $this->assertLessThanOrEqual(200, mb_strlen($d['seo']['description']));
        $this->assertStringNotContainsString('<b>', $d['seo']['description']);
        $this->assertSame(2000, (int) $this->charges()[0]['prompt_tokens']);
    }

    public function test_seo_model_down_no_charge(): void
    {
        $this->fakeAi([500, 500, 500, 500]);
        $config = ['pages' => [['key' => 'home', 'title' => '首页', 'sections' => [['id' => 's1', 'type' => 'hero', 'variant' => 'single', 'props' => ['slides' => [['title' => '专业评价']]]]]]]];
        $this->postJson('/api/v1/website/ai/seo', ['config' => $config], $this->aiHeaders())->assertStatus(422)->assertJsonPath('code', 'SITE_AI_FAILED');
        $this->assertCount(0, $this->charges());
    }

    public function test_requires_auth_context(): void
    {
        $this->fakeAi([]);
        $this->assertContains($this->postJson('/api/v1/website/ai/rewrite', ['type' => 'hero', 'props' => [], 'mode' => 'concise'])->status(), [401, 403]);
    }
}
