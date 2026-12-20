<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Feature\SiteAiKit\SiteAiTesting;
use Tests\TestCase;

/**
 * 统一点数（SITE_AI_POINTS_MODE，PT 交接单 §10）：官网起稿 / 改写 / SEO 先向 billing 冻结，做成了结算、没成全退；
 * 余额 0 冻结被拒 → 402，不调模型；不再经 ai-service 事后记定额。
 */
class SiteAiPointsModeTest extends TestCase
{
    use SiteAiTesting;

    /** @var list<array{path: string, body: array<string, mixed>, headers: array<string, mixed>}> */
    private array $calls = [];

    private int $available = 100;

    protected function setUp(): void
    {
        parent::setUp();
        $this->siteAiSetUp();
        Cache::flush();
        config(['site_ai.points_mode' => true, 'billing.url' => 'http://billing.test', 'billing.token' => 'test-billing-token']);
        Http::fake(['billing.test/api/v1/internal/billing/points/*' => function (HttpRequest $r) {
            $path = str_replace('/api/v1/internal/billing/points', '', (string) parse_url($r->url(), PHP_URL_PATH));
            $body = $r->method() === 'GET' ? [] : (array) $r->data();
            $this->calls[] = ['path' => $path, 'body' => $body, 'headers' => $r->headers()];
            $prices = ['site_draft' => 10, 'site_rewrite' => 1, 'site_seo' => 1];

            return match ($path) {
                '/prices' => Http::response(['code' => 'OK', 'data' => ['prices' => array_map(fn ($a, $p) => ['action' => $a, 'points' => $p], array_keys($prices), $prices)]]),
                '/quote' => Http::response(['code' => 'OK', 'data' => ['points' => $prices[$body['action']], 'available' => $this->available, 'enough' => $this->available >= $prices[$body['action']], 'auto_topup' => false]]),
                '/hold' => $this->available >= $prices[$body['action']]
                    ? Http::response(['code' => 'OK', 'data' => ['hold_id' => 77, 'points' => $prices[$body['action']], 'free' => false]])
                    : Http::response(['code' => 'QUOTA_EXCEEDED', 'message' => '点数不够', 'data' => ['meter' => 'points', 'need' => $prices[$body['action']], 'available' => $this->available]], 402),
                '/settle' => Http::response(['code' => 'OK', 'data' => ['hold_id' => 77, 'charged' => 1]]),
                default => Http::response(['code' => 'OK', 'data' => ['released' => true]]),
            };
        }]);
    }

    /** @return list<string> */
    private function paths(): array
    {
        return array_values(array_filter(array_column($this->calls, 'path'), fn ($p) => $p !== '/prices'));
    }

    private function props(): array
    {
        return ['title' => '我们的服务', 'subtitle' => '覆盖全周期', 'columns' => 4, 'items' => [
            ['icon' => 'shield', 'name' => '安全评价', 'desc' => '帮助企业识别风险。', 'link' => 'page:services'],
        ]];
    }

    public function test_rewrite_holds_then_settles_and_no_flat_charge_via_ai_service(): void
    {
        $this->fakeAi([['__tool' => 'submit_section_props', 'props' => ['title' => '专业技术服务'] + $this->props()]]);
        $r = $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'service_grid', 'props' => $this->props(), 'mode' => 'professional'], $this->aiHeaders())->assertOk();
        $this->assertSame(['/hold', '/settle'], $this->paths());
        $this->assertSame('site_rewrite', $this->calls[array_search('/hold', array_column($this->calls, 'path'))]['body']['action']);
        $this->assertSame(['101'], $this->calls[0]['headers']['X-Company-Id']);
        $this->assertSame(['site-service'], $this->calls[0]['headers']['X-Service-Name']);
        $this->assertSame(1.0, (float) $r->json('data.points'));
        $this->assertCount(0, $this->charges(), '点数模式不再经 ai-service 记定额');
    }

    public function test_rewrite_failure_refunds(): void
    {
        $same = ['__tool' => 'submit_section_props', 'props' => $this->props()];
        $this->fakeAi([$same, $same]);
        $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'service_grid', 'props' => $this->props(), 'mode' => 'concise'], $this->aiHeaders())->assertStatus(422);
        $this->assertSame(['/hold', '/cancel'], $this->paths());
    }

    public function test_zero_balance_blocks_rewrite_and_seo_before_calling_the_model(): void
    {
        $this->available = 0;
        $this->fakeAi([['__tool' => 'submit_section_props', 'props' => $this->props()]]);
        $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'service_grid', 'props' => $this->props(), 'mode' => 'concise'], $this->aiHeaders())
            ->assertStatus(402)->assertJsonPath('code', 'QUOTA_EXCEEDED')->assertJsonPath('data.meter', 'points');
        $this->assertSame(0, $this->llmCalls);
        $this->assertSame(['/hold'], $this->paths());
    }

    public function test_draft_holds_then_settles_and_zero_balance_is_402(): void
    {
        $this->fakeAi([$this->validModelOutput()]);
        $d = $this->postJson('/api/v1/website/ai/drafts', $this->wizardInput(), $this->aiHeaders())->assertOk()->json('data');
        $this->assertSame('done', $d['status']);
        $this->assertSame(['/quote', '/hold', '/settle'], $this->paths());
        $this->assertSame(10.0, (float) $d['charged_points']);
        $this->assertCount(0, $this->charges());

        $this->calls = [];
        $this->available = 0;
        $this->fakeAi([$this->validModelOutput()]);
        Cache::flush();
        $this->postJson('/api/v1/website/ai/drafts', $this->wizardInput(), $this->aiHeaders())->assertStatus(402)->assertJsonPath('data.meter', 'points');
        $this->assertSame(['/quote'], $this->paths());
    }

    public function test_draft_falling_back_to_defaults_refunds(): void
    {
        $this->fakeAi([500, 500, 500]);
        $d = $this->postJson('/api/v1/website/ai/drafts', $this->wizardInput(), $this->aiHeaders())->assertOk()->json('data');
        $this->assertSame('fallback', $d['source']);
        $this->assertSame(['/quote', '/hold', '/cancel'], $this->paths());
    }
}
