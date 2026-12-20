<?php

namespace Tests\Feature;

use App\Billing\UsageContext;
use App\Domain\Context\SessionContext;
use App\Domain\Generation\SessionService;
use App\Domain\Research\AiResearchNote;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Infrastructure\Llm\ModelRegistry;
use App\Infrastructure\Llm\WebSearch;
use App\Models\AiGenSession;
use App\Models\AiUsageLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 联网调研（契约 17 · A4，AG1）：Kimi 搜索（mock）→ 带来源链接的调研笔记；不可用时降级并说明；上限；企业开关；计费。
 */
class AiResearchTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $legacy;

    private FakeDeepSeekClient $kimi;

    protected function setUp(): void
    {
        parent::setUp();
        ModelHealth::forgetMemo();
        config(['ai_models.providers.kimi.api_key' => '', 'ai_models.providers.zhipu.api_key' => '', 'ai_models.providers.kimi.base_url' => 'https://kimi.test/v1']);
        $this->legacy = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->legacy);
    }

    private function enableKimi(): void
    {
        config(['ai_models.providers.kimi.api_key' => 'test-kimi']);
        $this->kimi = new FakeDeepSeekClient(['provider' => 'kimi', 'model' => 'kimi-k3.1-pro', 'register_label' => false]);
        $this->app->make(ModelRegistry::class)->useClient('kimi:kimi-k3.1-pro', $this->kimi);
        Http::fake([
            'kimi.test/v1/tools/search' => Http::response(['search_results' => [
                ['title' => '危险化学品仓库管理规定', 'url' => 'https://example.gov.cn/a', 'site_name' => '应急管理部', 'snippet' => '出入库须双人复核'],
                ['title' => 'GB 15603 常用化学危险品贮存通则', 'url' => 'https://example.org/b', 'snippet' => '分区分类存放'],
            ]], 200),
        ]);
    }

    private function newSession(int $company = 7): AiGenSession
    {
        return $this->app->make(SessionService::class)->create($company, 42, '做一个危化品仓库管理系统');
    }

    public function test_without_kimi_research_is_skipped_and_no_model_is_called(): void
    {
        $s = $this->newSession();
        $ctx = $this->app->make(SessionContext::class);

        $auto = $ctx->autoResearch($s->id, '危化品仓库');
        $this->assertFalse($auto['searched']);
        $this->assertSame('unavailable', $auto['reason']);
        // 契约 30 · 需求 8：自动联网搜不了就安静跳过，不拿原因打扰用户
        $this->assertNull($auto['message']);
        $this->assertCount(0, $this->legacy->calls);

        $out = $ctx->research($s->id, '危化品 仓库 规范');
        $this->assertSame('skipped', $out['status']);
        $this->assertSame([], $ctx->researchNotes($s->id));

        $this->postJson("/api/v1/ai/sessions/{$s->id}/research", ['query' => '危化品'], ['X-Company-Id' => '7', 'X-User-Id' => '42'])
            ->assertStatus(409)->assertJsonPath('reason', 'unavailable');
    }

    public function test_auto_research_searches_and_stores_notes_with_sources_and_charges_points(): void
    {
        $this->enableKimi();
        $s = $this->newSession();
        $this->app->make(UsageContext::class)->set(7, 42, UsageContext::SCENE_GENERATE, 'ai_session', $s->id);

        // fast：判断要搜、给检索词；然后整理笔记
        $this->kimi->pushJson(['need' => true, 'reason' => '危化品有专门法规', 'queries' => ['危险化学品 仓库 管理 规定']]);
        $this->kimi->pushJson(['summary' => '危化品仓库须分区存放、双人复核', 'findings' => [['point' => '出入库双人复核', 'sources' => [1]], ['point' => '分区分类存放', 'sources' => [2, 9]]]]);

        $ctx = $this->app->make(SessionContext::class);
        $auto = $ctx->autoResearch($s->id, '危化品仓库管理系统');
        $this->assertTrue($auto['searched'], (string) $auto['message']);

        $notes = $ctx->researchNotes($s->id);
        $this->assertCount(1, $notes);
        $this->assertSame('auto', $notes[0]['origin']);
        $this->assertSame('https://example.gov.cn/a', $notes[0]['sources'][0]['url']);
        // 越界的来源序号被丢掉
        $this->assertSame([2], $notes[0]['findings'][1]['sources']);
        Http::assertSent(fn ($r) => $r->url() === 'https://kimi.test/v1/tools/search' && $r['text_query'] === '危险化学品 仓库 管理 规定');

        // 整理笔记的提示里搜索结果当数据
        $this->assertStringContainsString('<reference_data kind="web_search">', $this->kimi->calls[1]['messages'][1]['content']);
        // 按次计费落账
        $this->assertSame(1, AiUsageLedger::query()->where('company_id', 7)->where('model', 'kimi-web-search')->count());

        $block = $ctx->promptBlock($s->id);
        $this->assertStringContainsString('https://example.gov.cn/a', $block);
    }

    public function test_session_limit_and_company_switch(): void
    {
        $this->enableKimi();
        config(['ai_models.research.max_per_session' => 1]);
        $s = $this->newSession();
        $this->kimi->pushJson(['summary' => 'x', 'findings' => []]);
        $ctx = $this->app->make(SessionContext::class);
        $this->assertSame('done', $ctx->research($s->id, '仓库')['status']);
        $second = $ctx->research($s->id, '仓库 规范');
        $this->assertSame('skipped', $second['status']);
        $this->assertStringContainsString('上限', (string) $second['message']);

        config(['ai_models.research.max_per_session' => 6]);
        $this->putJson('/api/v1/ai/context/settings', ['web_search_enabled' => false], ['X-Company-Id' => '7', 'X-User-Id' => '42'])->assertOk()
            ->assertJsonPath('data.web_search_enabled', false);
        $auto = $ctx->autoResearch($s->id, '仓库');
        $this->assertSame('company_disabled', $auto['reason']);
    }

    public function test_pending_notes_take_slots_so_concurrent_requests_cannot_exceed_the_limit(): void
    {
        // XA · RA P2-1：并发的请求都过了「请求时」那次检查，但 open() 原子地把 pending 也算进名额
        $this->enableKimi();
        config(['ai_models.research.max_per_session' => 2]);
        $s = $this->newSession();
        $service = $this->app->make(\App\Domain\Research\ResearchService::class);
        $a = $service->open($s, 42, '甲', 'manual');
        $b = $service->open($s, 42, '乙', 'manual');
        $c = $service->open($s, 42, '丙', 'manual');
        $this->assertSame(['pending', 'pending', 'skipped'], [$a->status, $b->status, $c->status]);
        $this->assertStringContainsString('上限', (string) $c->error);
        // skipped 的那条不会再去搜、也不扣点
        $this->assertSame('skipped', $service->run($c)->status);
        $this->assertSame(0, AiUsageLedger::query()->where('model', 'kimi-web-search')->count());

        // 接口：请求时的检查只看做完的（0 次），但 open() 发现 pending 已占满 → 409，不派任务
        $this->postJson("/api/v1/ai/sessions/{$s->id}/research", ['query' => '危化品 仓库'], ['X-Company-Id' => '7', 'X-User-Id' => '42'])
            ->assertStatus(409)->assertJsonPath('reason', 'session_limit');

        // 卡死 15 分钟以上的 pending 不再占名额
        AiResearchNote::query()->whereKey([$a->id, $b->id])->update(['created_at' => now()->subMinutes(20)]);
        $this->assertSame('pending', $service->open($s, 42, '丁', 'manual')->status);
    }

    public function test_manual_research_endpoint_runs_after_response(): void
    {
        $this->enableKimi();
        $s = $this->newSession();
        $this->kimi->pushJson(['summary' => '要点', 'findings' => [['point' => 'a', 'sources' => [1]]]]);
        $id = $this->postJson("/api/v1/ai/sessions/{$s->id}/research", ['query' => '危化品 仓库'], ['X-Company-Id' => '7', 'X-User-Id' => '42'])
            ->assertStatus(202)->json('data.id');
        $note = AiResearchNote::query()->findOrFail($id);
        $this->assertSame('done', $note->status, (string) $note->error);
        $res = $this->getJson("/api/v1/ai/sessions/{$s->id}/context", ['X-Company-Id' => '7', 'X-User-Id' => '42'])->assertOk();
        $this->assertSame('要点', $res->json('data.research.0.summary'));
        $this->assertSame('应急管理部', $res->json('data.research.0.sources.0.site_name'));
    }

    public function test_builtin_web_search_round_hands_arguments_back_unchanged(): void
    {
        $this->enableKimi();
        config(['ai_models.research.driver' => 'builtin']);
        $args = '{"search_result":{"search_id":"abc"},"usage":{"total_tokens":1200}}';
        $toolTurn = new \App\Infrastructure\DeepSeek\ChatResult(
            content: '',
            usage: new \App\Infrastructure\DeepSeek\TokenUsage(10, 5, 15),
            model: 'kimi-k3.1-pro',
            finishReason: 'tool_calls',
            toolCalls: [['id' => 'call_1', 'type' => 'builtin_function', 'function' => ['name' => '$web_search', 'arguments' => $args]]],
        );
        $client = new class(['provider' => 'kimi', 'model' => 'kimi-k3.1-pro', 'register_label' => false], $toolTurn) extends FakeDeepSeekClient
        {
            public array $seen = [];

            public function __construct(array $o, private readonly \App\Infrastructure\DeepSeek\ChatResult $first)
            {
                parent::__construct($o);
            }

            public function chat(array $messages, array $options = []): \App\Infrastructure\DeepSeek\ChatResult
            {
                $this->seen[] = ['messages' => $messages, 'options' => $options];
                if (count($this->seen) === 1) {
                    return $this->first;
                }

                return new \App\Infrastructure\DeepSeek\ChatResult('要点见 [规定](https://example.gov.cn/a)', new \App\Infrastructure\DeepSeek\TokenUsage(10, 5, 15), 'kimi-k3.1-pro');
            }
        };
        $this->app->make(ModelRegistry::class)->useClient('kimi:kimi-k3.1-pro', $client);

        $out = $this->app->make(WebSearch::class)->search('危化品', 5);
        $this->assertSame('https://example.gov.cn/a', $out['results'][0]['url']);
        $this->assertSame([['type' => 'builtin_function', 'function' => ['name' => '$web_search']]], $client->seen[0]['options']['tools']);
        $last = end($client->seen[1]['messages']);
        $this->assertSame(['role' => 'tool', 'tool_call_id' => 'call_1', 'name' => '$web_search', 'content' => $args], $last);
    }
}
