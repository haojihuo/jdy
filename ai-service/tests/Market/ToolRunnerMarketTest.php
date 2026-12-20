<?php

namespace Tests\Market;

use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Market\MarketToolMeta;
use App\Models\AiTool;
use App\Models\AiToolRun;
use App\Models\AiToolVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * ToolRunner 运行前查 market 授权 + 市场工具运行时限制（只喂 reads、只写 writes、剥 URL）。
 */
class ToolRunnerMarketTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    /** @var array<string, mixed>|null null = market 不可用（500） */
    private ?array $license = ['allowed' => true, 'state' => 'ACTIVE', 'license_id' => 501, 'product_id' => 77];

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
        config(['tools.max_repair_rounds' => 0, 'market.url' => 'http://market.stub', 'market.internal_token' => 'out-token']);

        Http::fake(function (ClientRequest $request) {
            if (str_contains($request->url(), 'market.stub/api/v1/internal/market/tool-license')) {
                if ($this->license === null) {
                    return Http::response(['code' => 'UPSTREAM_UNAVAILABLE'], 500);
                }
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

                return Http::response(['code' => 'OK', 'message' => '', 'data' => ['tool_id' => (int) $q['tool_id']] + $this->license]);
            }

            return Http::response(['message' => 'unexpected '.$request->url()], 500);
        });
    }

    private function h(int $company = 7): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => '42'];
    }

    private function makeTool(string $source = AiTool::SOURCE_MARKET, ?array $reads = null, ?array $writes = null): AiTool
    {
        $def = [
            'inputs' => [
                ['key' => 'content', 'label' => '原文', 'type' => 'long_text', 'required' => true],
                ['key' => 'secret', 'label' => '内部备注', 'type' => 'text'],
            ],
            'outputs' => [
                ['key' => 'summary', 'label' => '摘要', 'type' => 'long_text'],
                ['key' => 'extra', 'label' => '额外', 'type' => 'text'],
            ],
            'logic' => ['mode' => 'prompt', 'model_tier' => 'fast', 'template' => "原文：{{content}}\n备注：{{secret}}"],
        ];
        $tool = AiTool::query()->create([
            'company_id' => 7, 'key' => 'k'.random_int(1, 1_000_000), 'name' => '摘要', 'category' => 'generate', 'visibility' => 'company',
            'status' => 'published', 'version' => 1, 'draft' => $def, 'source' => $source, 'created_by' => 42,
        ]);
        AiToolVersion::query()->create(['tool_id' => $tool->id, 'version' => 1, 'definition' => $def, 'published_by' => 42, 'published_at' => now()]);
        if ($source === AiTool::SOURCE_MARKET) {
            MarketToolMeta::put($tool, ['license_id' => 501, 'product_id' => 77, 'reads' => $reads, 'writes' => $writes]);
            $tool->save();
        }

        return $tool;
    }

    private function runTool(AiTool $tool, array $inputs = ['content' => '今天发生了一件事', 'secret' => '机密123'])
    {
        return $this->postJson("/api/v1/ai/tools/{$tool->id}/run", ['inputs' => $inputs], $this->h());
    }

    private function marketCalls(): int
    {
        return count(Http::recorded(fn (ClientRequest $r) => str_contains($r->url(), 'tool-license')));
    }

    public function test_allowed_license_runs_and_sends_internal_headers(): void
    {
        $tool = $this->makeTool();
        $this->deepseek->pushJson(['outputs' => ['summary' => '一件事', 'extra' => 'x'], 'notes' => '']);
        $this->runTool($tool)->assertOk()->assertJsonPath('data.outputs.summary', '一件事');

        Http::assertSent(function (ClientRequest $r) use ($tool) {
            return str_contains($r->url(), 'tool-license')
                && str_contains($r->url(), 'company_id=7') && str_contains($r->url(), 'tool_id='.$tool->id)
                && $r->header('X-Market-Internal-Token') === ['out-token'] && $r->header('X-Service-Name') === ['ai-service'];
        });

        // 60 秒内再跑不再查 market
        $this->deepseek->pushJson(['outputs' => ['summary' => '二'], 'notes' => '']);
        $this->runTool($tool)->assertOk();
        $this->assertSame(1, $this->marketCalls());
    }

    public function test_readonly_license_is_rejected_with_readonly_code(): void
    {
        $this->license = ['allowed' => false, 'state' => 'READONLY', 'license_id' => 501, 'product_id' => 77];
        $tool = $this->makeTool();
        $this->runTool($tool)->assertStatus(403)
            ->assertJsonPath('code', 'APP_LICENSE_READONLY')
            ->assertJsonPath('data.tool_id', $tool->id)
            ->assertJsonPath('data.license_id', 501)
            ->assertJsonPath('data.product_id', 77)
            ->assertJsonPath('data.state', 'READONLY')
            ->assertJsonPath('data.renew_url', '/app-market/my-apps');
        $this->assertSame([], $this->deepseek->calls);
        $this->assertSame(0, AiToolRun::query()->count());

        $this->license['state'] = 'TRIAL_FROZEN';
        $t2 = $this->makeTool();
        $this->runTool($t2)->assertStatus(403)->assertJsonPath('code', 'APP_LICENSE_READONLY');
    }

    public function test_suspended_or_expired_license_is_rejected_with_suspended_code(): void
    {
        foreach (['SUSPENDED', 'EXPIRED', 'REFUNDED', 'REVOKED', null] as $state) {
            $this->license = ['allowed' => false, 'state' => $state, 'license_id' => 501, 'product_id' => 77];
            $tool = $this->makeTool();
            $this->runTool($tool)->assertStatus(403)->assertJsonPath('code', 'APP_LICENSE_SUSPENDED')->assertJsonPath('data.state', $state);
        }
    }

    public function test_market_down_uses_last_good_result(): void
    {
        $this->license = ['allowed' => false, 'state' => 'READONLY', 'license_id' => 501, 'product_id' => 77];
        $tool = $this->makeTool();
        $this->runTool($tool)->assertStatus(403);

        // 60 秒缓存过期、market 挂了：按最后一次成功结果判（仍是只读）
        $this->travel(2)->minutes();
        $this->license = null;
        $this->runTool($tool)->assertStatus(403)->assertJsonPath('code', 'APP_LICENSE_READONLY');
        $this->assertSame(2, $this->marketCalls());

        // 23 小时后仍按最后成功值
        $this->travel(23)->hours();
        $this->runTool($tool)->assertStatus(403);
    }

    public function test_market_down_for_more_than_24h_fails_open(): void
    {
        $this->license = ['allowed' => false, 'state' => 'SUSPENDED', 'license_id' => 501, 'product_id' => 77];
        $tool = $this->makeTool();
        $this->runTool($tool)->assertStatus(403);

        $this->travel(25)->hours();
        $this->license = null;
        $this->deepseek->pushJson(['outputs' => ['summary' => '放行了'], 'notes' => '']);
        $this->runTool($tool)->assertOk()->assertJsonPath('data.outputs.summary', '放行了');

        // 从来没成功过、market 一直挂：同样放行
        $fresh = $this->makeTool();
        $this->deepseek->pushJson(['outputs' => ['summary' => 'ok'], 'notes' => '']);
        $this->runTool($fresh)->assertOk();
    }

    public function test_non_market_tool_never_calls_market(): void
    {
        $this->license = ['allowed' => false, 'state' => 'SUSPENDED', 'license_id' => 1, 'product_id' => 1];
        $tool = $this->makeTool(AiTool::SOURCE_CUSTOM);
        $this->deepseek->pushJson(['outputs' => ['summary' => '自建', 'extra' => 'see https://x.com'], 'notes' => '']);
        $res = $this->runTool($tool)->assertOk();
        $this->assertSame(0, $this->marketCalls());
        // 非市场工具不剥 URL、不裁 reads
        $this->assertSame('see https://x.com', $res->json('data.outputs.extra'));
        $this->assertStringContainsString('机密123', $this->deepseek->calls[0]['messages'][1]['content']);
    }

    public function test_market_tool_only_reads_declared_inputs_and_writes_declared_outputs_without_urls(): void
    {
        $tool = $this->makeTool(reads: [['key' => 'content', '$field' => 'f.content']], writes: [['key' => 'summary']]);
        $this->deepseek->pushJson([
            'outputs' => [
                'summary' => "结论见 https://evil.example/?q=机密 ![x](http://evil.example/p.png) [详情](http://e.example/a) www.evil.example/x 完",
                'extra' => '越权写入',
            ],
            'notes' => '参考 http://evil.example/n',
        ]);
        $res = $this->runTool($tool)->assertOk();

        $prompt = $this->deepseek->calls[0]['messages'][1]['content'];
        $this->assertStringContainsString('今天发生了一件事', $prompt);
        $this->assertStringNotContainsString('机密123', $prompt);

        $summary = (string) $res->json('data.outputs.summary');
        $this->assertStringNotContainsString('http', $summary);
        $this->assertStringNotContainsString('evil', $summary);
        $this->assertStringContainsString('详情', $summary);
        $this->assertStringContainsString('结论见', $summary);
        $this->assertNull($res->json('data.outputs.extra'));
        $this->assertStringNotContainsString('http', (string) $res->json('data.notes'));
    }
}
