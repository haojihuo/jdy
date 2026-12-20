<?php

namespace Tests\Feature;

use App\SiteAi\Draft\DraftInput;
use App\SiteAi\Draft\IndustryLibrary;
use App\SiteAi\Validation\SiteConfigValidator;
use Illuminate\Support\Facades\Http;
use Tests\Feature\SiteAiKit\SiteAiTesting;
use Tests\TestCase;

/**
 * S4 起稿：3 套方案、校验、修正重试一次、退回行业默认组合、扣 30 点且失败不扣、额度不够 402、跨企业、开关。
 */
class SiteAiDraftTest extends TestCase
{
    use SiteAiTesting;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siteAiSetUp();
    }

    private function draft(array $input, int $company = 101): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/website/ai/drafts', $input, $this->aiHeaders($company));
    }

    public function test_valid_ai_output_gives_three_valid_plans_and_charges_30_once(): void
    {
        $this->fakeAi([$this->validModelOutput()]);
        $r = $this->draft($this->wizardInput())->assertOk();
        $d = $r->json('data');
        $this->assertSame('done', $d['status']);
        $this->assertSame('ai', $d['source']);
        $this->assertCount(3, $d['plans']);
        $themes = array_column($d['plans'], 'theme');
        $this->assertCount(3, array_unique($themes), '三套主题不同');
        $v = app(SiteConfigValidator::class);
        foreach ($d['plans'] as $p) {
            $this->assertSame('ai', $p['source']);
            $this->assertSame([], $v->validate($p['config']), '方案 '.$p['key'].' 要合法');
            $this->assertStringContainsString('AI·', json_encode($p['config'], JSON_UNESCAPED_UNICODE));
        }
        $this->assertSame(1, $this->llmCalls);
        $charges = $this->charges();
        $this->assertCount(1, $charges);
        $this->assertSame(30000, (int) $charges[0]['prompt_tokens']);
        $this->assertSame('site_ai_draft', $charges[0]['ref_type']);
        $this->assertSame(101, (int) $charges[0]['company_id']);
        $this->assertSame(30.0, (float) $d['charged_points']);
        $this->assertNotEmpty($d['summary']['nav']);
    }

    public function test_invalid_output_is_repaired_by_one_retry(): void
    {
        $bad = $this->validModelOutput();
        foreach ($bad['site']['pages'] as &$p) {
            if ($p['key'] === 'home') {
                foreach ($p['sections'] as &$s) {
                    if ($s['type'] === 'hero') {
                        $s['props']['slides'] = []; // 必填、至少 1 张：本地修不了，要交回模型
                    }
                }
            }
        }
        unset($p, $s);
        $this->fakeAi([$bad, $this->validModelOutput()]);
        $d = $this->draft($this->wizardInput())->assertOk()->json('data');
        $this->assertSame(2, $this->llmCalls, '修正重试一次');
        $this->assertSame('ai', $d['source']);
        $this->assertContains('repair', array_column($d['steps'], 'key'));
        $this->assertCount(1, $this->charges());
    }

    public function test_invalid_twice_falls_back_to_industry_default_and_does_not_charge(): void
    {
        $bad = ['site' => ['brand' => ['name' => 'x'], 'nav' => [], 'pages' => [['key' => 'home', 'title' => '首页', 'sections' => [['id' => 's1', 'type' => 'hero', 'variant' => 'carousel', 'props' => ['slides' => []]]]]], 'seo' => []], 'plans' => [['name' => 'a', 'theme' => 'steady-blue', 'summary' => '', 'home' => []]]];
        $this->fakeAi([$bad, $bad]);
        $d = $this->draft($this->wizardInput())->assertOk()->json('data');
        $this->assertSame(2, $this->llmCalls);
        $this->assertSame('fallback', $d['source']);
        $this->assertSame(0.0, (float) $d['charged_points']);
        $this->assertCount(0, $this->charges(), '失败不扣点');
        $v = app(SiteConfigValidator::class);
        foreach ($d['plans'] as $p) {
            $this->assertSame('fallback', $p['source']);
            $this->assertSame([], $v->validate($p['config']));
        }
    }

    public function test_model_down_falls_back_without_charge(): void
    {
        $this->fakeAi([500, 500, 500, 500]);
        $d = $this->draft($this->wizardInput())->assertOk()->json('data');
        $this->assertSame('fallback', $d['source']);
        $this->assertCount(3, $d['plans']);
        $this->assertCount(0, $this->charges());
    }

    public function test_no_model_key_falls_back_without_calling(): void
    {
        config(['site_ai.providers.deepseek.key' => '']);
        $this->fakeAi([]);
        $d = $this->draft($this->wizardInput())->assertOk()->json('data');
        $this->assertSame('fallback', $d['source']);
        $this->assertSame(0, $this->llmCalls);
        $this->assertCount(0, $this->charges());
    }

    public function test_quota_not_enough_is_402_and_no_model_call(): void
    {
        $this->fakeAi([$this->validModelOutput()], 12.0);
        $this->draft($this->wizardInput())->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED')->assertJsonPath('data.need', 30);
        $this->assertSame(0, $this->llmCalls);
        $this->assertCount(0, $this->charges());
    }

    public function test_quota_not_enforced_lets_it_run(): void
    {
        $this->fakeAi([$this->validModelOutput()], 0.0, false);
        $this->draft($this->wizardInput())->assertOk()->assertJsonPath('data.source', 'ai');
    }

    public function test_output_is_sanitized_xss_and_foreign_images_removed(): void
    {
        $out = $this->validModelOutput();
        $out['site']['nav'][] = ['title' => '坏链接', 'link' => 'javascript:alert(1)'];
        $out['site']['nav'][] = ['title' => '外链', 'link' => 'https://phish.example/login'];
        foreach ($out['site']['pages'] as &$p) {
            foreach ($p['sections'] as &$s) {
                if ($s['type'] === 'text_image') {
                    $s['props']['body'] = '<script>alert(1)</script><p onclick="x()">简介</p><a href="javascript:alert(1)">x</a><iframe src="https://evil.example"></iframe>';
                    $s['props']['image'] = 'https://evil.example/x.png';
                }
                if ($s['type'] === 'hero') {
                    $s['props']['slides'][0]['button'] = ['text' => '看看', 'link' => 'javascript:alert(1)'];
                    $s['props']['slides'][0]['image'] = 'data:image/png;base64,AAAA';
                }
            }
        }
        unset($p, $s);
        $out['site']['custom_css'] = 'body{background:url(https://evil.example)}';
        $this->fakeAi([$out]);
        $d = $this->draft($this->wizardInput(['assets' => [['kind' => 'logo', 'url' => 'asset:12']]]))->assertOk()->json('data');
        $this->assertSame('done', $d['status'], json_encode($d, JSON_UNESCAPED_UNICODE));
        $json = json_encode($d['plans'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['<script', 'javascript:', 'onclick', '<iframe', 'evil.example', 'phish.example', 'data:image', 'custom_css'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, '不该出现 '.$needle);
        }
        $this->assertSame('asset:12', $d['plans'][0]['config']['brand']['logo']);
    }

    public function test_draft_is_scoped_to_company(): void
    {
        config(['site_ai.async' => true]);
        $this->fakeAi([]);
        $id = $this->draft($this->wizardInput())->assertStatus(202)->json('data.id');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{32}$/', $id);
        // 测试里请求结束就跑完了 terminating 回调；线上是响应发出去以后才跑
        $this->assertContains($this->getJson('/api/v1/website/ai/drafts/'.$id, $this->aiHeaders(101))->assertOk()->json('data.status'), ['running', 'done']);
        $this->getJson('/api/v1/website/ai/drafts/'.$id, $this->aiHeaders(202))->assertStatus(404);
        $this->assertNull($this->getJson('/api/v1/website/ai/drafts/'.$id, $this->aiHeaders(101))->json('data.company_id'));
    }

    public function test_second_draft_while_running_is_409(): void
    {
        $this->fakeAi([]);
        $this->assertTrue(\Illuminate\Support\Facades\Cache::lock('site_ai:draft-lock:101', 300)->get(), '模拟上一次还在跑');
        $this->draft($this->wizardInput())->assertStatus(409)->assertJsonPath('code', 'SITE_AI_BUSY');
        $this->draft($this->wizardInput(), 102)->assertOk();
    }

    public function test_disabled_switch_is_503(): void
    {
        config(['site_ai.enabled' => false]);
        $this->fakeAi([]);
        $this->draft($this->wizardInput())->assertStatus(503)->assertJsonPath('code', 'SITE_AI_DISABLED');
    }

    public function test_input_validation(): void
    {
        $this->fakeAi([]);
        $this->draft(['industry' => 'safety'])->assertStatus(422)->assertJsonPath('code', 'SITE_AI_INVALID_INPUT');
        $this->draft($this->wizardInput(['columns' => ['evil']]))->assertStatus(422);
        $this->draft($this->wizardInput(['phone' => '<script>']))->assertStatus(422);
    }

    public function test_options(): void
    {
        $this->fakeAi([]);
        $d = $this->getJson('/api/v1/website/ai/options', $this->aiHeaders())->assertOk()->json('data');
        $this->assertSame(['safety', 'manufacturing', 'general'], array_values(array_intersect(['safety', 'manufacturing', 'general'], array_column($d['industries'], 'key'))));
        $this->assertSame(30.0, (float) $d['points']['draft']);
        $this->assertSame(2.0, (float) $d['points']['rewrite']);
        $this->assertTrue($d['model_ready']);
    }

    public function test_every_industry_default_combination_is_valid(): void
    {
        $lib = app(IndustryLibrary::class);
        $v = app(SiteConfigValidator::class);
        $this->fakeAi([500, 500, 500, 500]);
        foreach (['safety', 'manufacturing', 'general'] as $ind) {
            foreach ([['services', 'about', 'contact'], array_keys(IndustryLibrary::COLUMNS)] as $cols) {
                $d = $this->draft($this->wizardInput(['industry' => $ind, 'columns' => $cols]), 300 + crc32($ind) % 100)->assertOk()->json('data');
                foreach ($d['plans'] as $p) {
                    $this->assertSame([], $v->validate($p['config']), $ind.' '.$p['key']);
                    $this->assertNotEmpty($p['config']['pages'][0]['sections'], $ind.' 首页不能是空的');
                }
            }
            $input = DraftInput::normalize($this->wizardInput(['industry' => $ind]), $lib);
            $this->assertNotEmpty($lib->build($input, 0)['pages']);
        }
        $this->assertSame('manufacturing', $lib->resolve('机械加工'));
        $this->assertSame('general', $lib->resolve('不认识的行业'));
    }

    public function test_reference_structure_is_used_but_no_text_copied(): void
    {
        $html = '<html><body><nav><a href="/about">关于海鸥</a><a href="/news">新闻中心</a><a href="/cases">工程业绩</a></nav>'
            .'<div class="banner">海鸥独家标语XYZ</div><section class="news"><h2>新闻</h2></section><section id="partner"><h2>合作客户</h2></section></body></html>';
        $this->app->instance(\App\SiteAi\Reference\UrlGuard::class, new \App\SiteAi\Reference\UrlGuard(fn () => ['93.184.216.34']));
        $this->app->instance(\App\SiteAi\Reference\HttpTransport::class, new class($html) extends \App\SiteAi\Reference\HttpTransport
        {
            public function __construct(private string $html) {}

            public function fetch(array $target, float $timeout, int $maxBytes, string $userAgent): array
            {
                return ['status' => 200, 'location' => null, 'content_type' => 'text/html; charset=utf-8', 'body' => $this->html, 'too_large' => false];
            }
        });
        $this->fakeAi([500, 500, 500, 500]);
        $d = $this->draft($this->wizardInput(['reference_url' => 'https://ref.example.com/']))->assertOk()->json('data');
        $this->assertSame(['about', 'news', 'cases'], $d['reference']['columns']);
        $this->assertSame(['hero', 'news_list', 'partners'], $d['reference']['sections']);
        $this->assertStringNotContainsString('海鸥', json_encode($d, JSON_UNESCAPED_UNICODE));
    }
}
