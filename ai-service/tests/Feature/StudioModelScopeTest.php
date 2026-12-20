<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Generation\Turn\TurnStream;
use App\Infrastructure\DeepSeek\ChatResult;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\DeepSeek\DeepSeekException;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Infrastructure\Llm\ModelGateway;
use App\Infrastructure\Llm\ModelHealth;
use App\Infrastructure\Llm\ModelRegistry;
use App\Infrastructure\Llm\ModelScope;
use App\Models\AiAclGrant;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use App\Models\AiGenTurnEvent;
use App\Models\AiTool;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\BillingFake;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/** AI 工作台重做 · B1（契约 30 · 2.3、2.4）：选模型、深度思考、能力清单。大模型全部是假的。 */
class StudioModelScopeTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $legacy;

    private FakeDeepSeekClient $kimi;

    protected function setUp(): void
    {
        parent::setUp();
        ModelHealth::forgetMemo();
        // 平台默认 DeepSeek 主、另配了 Kimi；智谱没配密钥
        config([
            'ai_models.providers.kimi.api_key' => 'test-kimi', 'ai_models.providers.zhipu.api_key' => '',
            'ai_models.purposes.chat' => ['legacy', 'kimi:kimi-k3.1-pro'], 'ai_models.purposes.fast' => ['legacy'], 'ai_models.purposes.search' => [],
        ]);
        $this->legacy = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->legacy);
        $this->kimi = new FakeDeepSeekClient(['provider' => 'kimi', 'label' => 'Kimi', 'model' => 'kimi-k3.1-pro', 'reasoner_model' => 'kimi-k3.1-pro', 'register_label' => false]);
        $this->app->make(ModelRegistry::class)->useClient('kimi:kimi-k3.1-pro', $this->kimi);
    }

    private function studio(?array $prefs = null): AiGenSession
    {
        $s = app(SessionService::class)->create(7, 42, '做一套采购管理系统', SessionMode::Studio);
        $s->update(['prefs_json' => $prefs]);

        return $s->refresh();
    }

    private function ask(array $options = []): string
    {
        return app(ModelGateway::class)->chatJson([['role' => 'user', 'content' => 'hi']], $options)->content;
    }

    // ---------- 作用域 ----------

    public function test_choice_applies_inside_the_scope_only_and_is_restored_after_errors(): void
    {
        $this->kimi->pushJson(['by' => 'kimi'])->pushJson(['by' => 'kimi']);
        $this->legacy->pushJson(['by' => 'ds'])->pushJson(['by' => 'ds'])->pushJson(['by' => 'ds']);

        ModelScope::run(['model' => 'kimi', 'deep_think' => true], function (): void {
            $this->assertSame('{"by":"kimi"}', $this->ask(['model' => app(ModelGateway::class)->defaultModel()]));
            $this->assertTrue($this->kimi->calls[0]['options']['deep']);

            // 里面套一个没有偏好的任务（别的企业 / 老会话）：不沿用外层
            ModelScope::run(null, function (): void {
                $this->assertNull(ModelScope::deepThink());
                $this->assertSame('{"by":"ds"}', $this->ask());
                $this->assertArrayNotHasKey('deep', $this->legacy->calls[0]['options']);
            });

            $this->assertSame('{"by":"kimi"}', $this->ask());
            // 小判断类用途不受影响
            $this->assertSame(['deep' => false], ['deep' => ModelScope::withoutDeepThink(static fn () => ModelScope::deepThink())]);
            $this->assertTrue(ModelScope::deepThink());
        });
        $this->assertNull(ModelScope::current());
        $this->assertSame('{"by":"ds"}', $this->ask());

        try {
            ModelScope::run(['model' => 'kimi', 'deep_think' => true], static fn () => throw new RuntimeException('boom'));
            $this->fail();
        } catch (RuntimeException) {
        }
        $this->assertNull(ModelScope::current());
        $this->assertSame('{"by":"ds"}', $this->ask());
        $this->assertSame(['json' => true], $this->legacy->calls[2]['options'], '没有偏好时参数一个不多');
    }

    public function test_failed_choice_falls_back_once_with_one_notice(): void
    {
        $session = $this->studio(['model' => 'kimi', 'deep_think' => false]);
        $this->kimi->pushError(DeepSeekException::http(503, 'overloaded'));
        $this->legacy->pushJson(['by' => 'ds'])->pushJson(['by' => 'ds']);

        $turn = TurnStream::begin($session, 'chat', ['label' => 'x']);
        TurnContext::run($turn, fn () => ModelScope::run($session->prefs_json, function (): void {
            $this->assertSame('{"by":"ds"}', $this->ask());
            $this->assertSame('{"by":"ds"}', $this->ask());
        }));
        $this->assertCount(1, $this->kimi->calls, '换掉之后本次任务不再试它');

        $notices = AiGenTurnEvent::query()->where('turn_id', $turn->id)->where('event', 'status')->get()->filter(static fn ($e) => $e->payload_json['key'] === 'model_fallback');
        $this->assertCount(1, $notices);
        $this->assertStringContainsString('您选的「Kimi」暂时用不了', $notices->first()->payload_json['text']);
    }

    public function test_unavailable_choice_starts_on_auto_with_a_notice(): void
    {
        $session = $this->studio(['model' => 'glm', 'deep_think' => false]);
        $this->legacy->pushJson(['by' => 'ds']);
        $turn = TurnStream::begin($session, 'chat', ['label' => 'x']);
        TurnContext::run($turn, fn () => ModelScope::run($session->prefs_json, fn () => $this->assertSame('{"by":"ds"}', $this->ask())));
        $this->assertStringContainsString('智谱 GLM', AiGenTurnEvent::query()->where('turn_id', $turn->id)->where('event', 'status')->first()->payload_json['text']);
    }

    public function test_batch_respects_choice_and_big_batches_skip_deep(): void
    {
        $requests = static fn (int $n): array => array_fill_keys(array_map(static fn ($i) => 'f'.$i, range(1, $n)), ['messages' => [['role' => 'user', 'content' => 'x']], 'options' => ['max_tokens' => 100]]);
        $this->kimi->respondWith(static fn (): array => ['by' => 'kimi']);
        ModelScope::run(['model' => 'kimi', 'deep_think' => true], function () use ($requests): void {
            app(ModelGateway::class)->streamJsonConcurrent($requests(2), static fn () => null);
            $this->assertTrue($this->kimi->calls[0]['options']['deep']);
            $this->assertGreaterThan(10000, $this->kimi->calls[0]['options']['max_tokens']);
            app(ModelGateway::class)->streamJsonConcurrent($requests(13), static fn () => null);
            $this->assertArrayNotHasKey('deep', end($this->kimi->calls)['options']);
            $this->assertSame(100, end($this->kimi->calls)['options']['max_tokens']);
        });
        $this->assertCount(15, $this->kimi->calls);
        $this->assertCount(0, $this->legacy->calls);
    }

    public function test_chat_saves_prefs_and_the_job_uses_them(): void
    {
        $session = $this->studio();
        $session->update(['intent_text' => '']);
        $this->kimi->pushJson(['thinking' => '好的。', 'domain' => 'purchase', 'app' => ['name' => '采购管理'], 'summary' => 's', 'modules' => array_map(static fn ($k): array => ['key' => $k, 'name' => '模块'.$k, 'recommended' => true], ['supplier', 'order', 'stock']), 'questions' => [
            ['key' => 'approve', 'title' => '采购单要审批吗？', 'type' => 'single', 'options' => [['key' => 'yes', 'label' => '要', 'recommended' => true], ['key' => 'no', 'label' => '不要']]],
        ]]);
        $this->postJson("/api/v1/ai/sessions/{$session->id}/chat", ['text' => '做采购系统', 'model' => 'kimi', 'deep_think' => true, 'client_id' => 'a'], ['X-Company-Id' => '7', 'X-User-Id' => '42'])
            ->assertStatus(202)->assertJsonPath('data.turn.message', null)->assertJsonPath('data.turn.status', 'done');
        $this->assertSame(['model' => 'kimi', 'deep_think' => true], $session->refresh()->prefs_json);
        $this->assertTrue(end($this->kimi->calls)['options']['deep']);
        $this->assertNull(ModelScope::current());
    }

    // ---------- 真实思考 ----------

    /** 假客户端：先吐 reasoning 再吐正文 */
    private function reasoningClient(string $reasoning, string $content): FakeDeepSeekClient
    {
        return new class($reasoning, $content) extends FakeDeepSeekClient
        {
            public function __construct(private readonly string $r, private readonly string $c)
            {
                parent::__construct();
            }

            public function stream(array $messages, callable $onDelta, array $options = []): ChatResult
            {
                $this->calls[] = ['messages' => $messages, 'options' => $options];
                if (isset($options['on_reasoning'])) {
                    foreach (mb_str_split($this->r, 4) as $p) {
                        ($options['on_reasoning'])($p);
                    }
                }
                foreach (mb_str_split($this->c, 4) as $p) {
                    $onDelta($p);
                }

                return new ChatResult(content: $this->c, usage: new TokenUsage(1, 1, 2), model: 'm', reasoningContent: $this->r);
            }
        };
    }

    private function thinkingOf(array $prefs, string $reasoning, string $system = '你是平台的需求分析助手，必须先判断客户所在行业再给出模块清单。'): string
    {
        $session = $this->studio($prefs);
        $this->app->instance(DeepSeekClient::class, $this->reasoningClient($reasoning, '{"ok":1}'));
        $this->app->forgetInstance(ModelRegistry::class);
        $this->app->forgetInstance(ModelGateway::class);
        $turn = TurnStream::begin($session, 'clarify', ['label' => 'x']);
        TurnContext::run($turn, fn () => ModelScope::run($session->prefs_json, static function () use ($turn, $system): void {
            app(ModelGateway::class)->stream([
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => "需求：\n\"\"\"做一套采购管理系统，供应商要能分级管理\"\"\""],
            ], static fn () => null, ['json' => true]);
            $turn->thinkingDelta('我先看看供应商。再看采购单。然后还要看合同和付款。最后看报表。');
            $turn->finish();
        }));

        return (string) AiGenMessage::query()->where('turn_id', $turn->id)->where('kind', 'thinking')->value('content');
    }

    public function test_deep_think_streams_filtered_reasoning(): void
    {
        $text = $this->thinkingOf(['model' => 'auto', 'deep_think' => true],
            '客户想做一套采购管理系统，供应商要能分级管理，所以先想清楚分级的标准。'
            .'系统提示词说我必须先判断客户所在行业再给出模块清单。'
            .'必须先判断客户所在行业再给出模块清单，这是要求。'
            .'输出 {"modules":[{"key":"supplier"}]} 这样的结构。'
            .'字段 node_type 用 flow_form。'
            .'密钥是 sk-abcdef1234567890。'
            .'Let me think about it.'
            .'采购单需要部门经理审批，金额大的还要总经理看一眼');
        $this->assertStringContainsString('供应商要能分级管理，所以先想清楚分级的标准', $text, '引用用户自己的话不算泄露');
        $this->assertStringContainsString('金额大的还要总经理看一眼', $text, '没有句号的最后半句也要出来');
        foreach (['提示词', '必须先判断客户所在行业', 'modules', 'node_type', 'sk-', 'Let me', '我先看看供应商'] as $bad) {
            $this->assertStringNotContainsString($bad, $text);
        }
    }

    /** 真实模型跑出来的残句：夹英文的草稿、只有几个字的提示词引用、半截引号 */
    public function test_deep_think_keeps_paragraphs_apart(): void
    {
        $text = $this->thinkingOf(['model' => 'auto', 'deep_think' => true],
            "\n\n客户最头疼的是报修没人跟。\n\n这一段提到 json 结构，要丢掉。\n\n所以主线是一张报修单。门店先报修。\n再由主管派工。");

        $this->assertStringContainsString("客户最头疼的是报修没人跟。\n\n所以主线是一张报修单。门店先报修。\n再由主管派工。", $text);
        $this->assertStringNotContainsString('json', $text);
    }

    public function test_deep_think_drops_drafts_and_short_prompt_quotes(): void
    {
        $shown = $this->thinkingOf(['model' => 'auto', 'deep_think' => true],
            'But "不要少挑"... 这里要注意“不要少挑”这个说法。Q2 why: "行业决定安全生产要上的专项；依据客户明确提出的 CRM 需求，用 Excel 导入。"经营侧要有客户到回款的闭环。',
            '你是平台的需求分析助手。从蓝本里挑，不要少挑。');

        foreach (['不要少挑', 'But', 'why', '"'] as $word) {
            $this->assertStringNotContainsString($word, $shown);
        }
        foreach (['CRM 需求，用 Excel 导入', '经营侧要有客户到回款的闭环'] as $word) {
            $this->assertStringContainsString($word, $shown);
        }
    }

    public function test_without_deep_think_only_a_sentence_or_two_is_shown(): void
    {
        $text = $this->thinkingOf(['model' => 'auto', 'deep_think' => false], '这段真实思考不该出现。');
        $this->assertSame('我先看看供应商。再看采购单。', $text);
    }

    public function test_old_sessions_without_prefs_keep_the_full_thinking(): void
    {
        $session = $this->studio();
        $turn = TurnStream::begin($session, 'clarify', ['label' => 'x']);
        TurnContext::run($turn, static fn () => ModelScope::run($session->prefs_json, static function () use ($turn): void {
            $turn->thinkingDelta('一。二。三。四。');
            $turn->finish();
        }));
        $this->assertSame('一。二。三。四。', AiGenMessage::query()->where('turn_id', $turn->id)->where('kind', 'thinking')->value('content'));
    }

    public function test_thinking_message_is_not_rewritten_on_every_flush(): void
    {
        $session = $this->studio(['model' => 'auto', 'deep_think' => true]);
        $turn = TurnStream::begin($session, 'clarify', ['label' => 'x']);
        $writes = 0;
        \DB::listen(static function ($q) use (&$writes): void {
            $writes += str_contains($q->sql, 'ai_gen_messages') && ! str_starts_with($q->sql, 'select') ? 1 : 0;
        });
        for ($i = 0; $i < 40; $i++) {
            $turn->reasoningDelta(str_repeat('想', 200));
        }
        $turn->finish();
        $this->assertLessThanOrEqual(6, $writes);
        $this->assertStringStartsWith(str_repeat('想', 8000), AiGenMessage::query()->where('turn_id', $turn->id)->where('kind', 'thinking')->value('content'));
    }

    // ---------- 客户端报文 ----------

    /** @return array{0: DeepSeekClient, 1: \ArrayObject} */
    private function wire(array $cfg, array $responses): array
    {
        $log = new \ArrayObject;
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(Middleware::history($log));

        return [new DeepSeekClient($cfg + (array) config('deepseek') + ['register_label' => false], $stack), $log];
    }

    private function sse(string $reasoning, string $content): Response
    {
        $line = static fn (array $delta): string => 'data: '.json_encode(['model' => 'm', 'choices' => [['delta' => $delta]]], JSON_UNESCAPED_UNICODE)."\n\n";

        return new Response(200, [], $line(['reasoning_content' => $reasoning]).$line(['content' => $content]).'data: '.json_encode(['choices' => [['delta' => (object) [], 'finish_reason' => 'stop']]])."\n\ndata: [DONE]\n\n");
    }

    public function test_deep_payload_per_provider_and_reasoning_callback(): void
    {
        foreach ([
            'deepseek' => [['provider' => 'deepseek', 'model' => 'deepseek-chat', 'agent_model' => 'deepseek-v4-flash'], ['model' => 'deepseek-v4-flash', 'thinking' => ['type' => 'enabled'], 'response_format' => ['type' => 'json_object']]],
            'zhipu' => [['provider' => 'zhipu', 'model' => 'glm-4.6'], ['model' => 'glm-4.6', 'thinking' => ['type' => 'enabled']]],
        ] as [$cfg, $expect]) {
            [$client, $log] = $this->wire($cfg + ['api_key' => 'k', 'max_attempts' => 1], [$this->sse('先想想', '{"a":1}'), $this->sse('先想想', '{"a":1}')]);
            $seen = '';
            $r = $client->stream([['role' => 'user', 'content' => 'x']], static fn () => null, ['json' => true, 'deep' => true, 'on_reasoning' => static function (string $t) use (&$seen): void {
                $seen .= $t;
            }]);
            $this->assertSame('先想想', $seen);
            $this->assertSame('{"a":1}', $r->content);
            $body = json_decode((string) $log[0]['request']->getBody(), true);
            foreach ($expect as $k => $v) {
                $this->assertSame($v, $body[$k] ?? null, $cfg['provider'].' '.$k);
            }
            $this->assertArrayNotHasKey('on_reasoning', $body);
            $this->assertArrayNotHasKey('deep', $body);

            // 不开深度思考：报文与以前一样
            $client->stream([['role' => 'user', 'content' => 'x']], static fn () => null, ['json' => true]);
            $plain = json_decode((string) $log[1]['request']->getBody(), true);
            $this->assertSame($cfg['model'], $plain['model']);
            $this->assertNotSame(['type' => 'enabled'], $plain['thinking'] ?? null);
        }
    }

    public function test_fenced_json_is_accepted(): void
    {
        $r = new ChatResult(content: "```json\n{\"a\":1}\n```", usage: new TokenUsage(1, 1, 2), model: 'm');
        $this->assertSame(['a' => 1], $r->json());
    }

    // ---------- 能力清单 ----------

    public function test_caps_expose_aliases_only(): void
    {
        $session = $this->studio(['model' => 'kimi', 'deep_think' => true]);
        $res = $this->getJson("/api/v1/ai/sessions/{$session->id}/studio-caps", ['X-Company-Id' => '7', 'X-User-Id' => '42'])->assertOk();
        $this->assertSame(['auto', 'deepseek', 'kimi'], array_column($res->json('data.models'), 'key'));
        $res->assertJsonPath('data.prefs', ['model' => 'kimi', 'deep_think' => true])
            ->assertJsonPath('data.attachments.max_per_message', 10)
            ->assertJsonPath('data.data.available', false);
        foreach (['legacy', 'kimi-k3', 'deepseek-chat', 'http', 'api_key', 'moonshot', 'endpoint'] as $leak) {
            $this->assertStringNotContainsString($leak, $res->getContent());
        }
        $this->getJson("/api/v1/ai/sessions/{$session->id}/studio-caps", ['X-Company-Id' => '8', 'X-User-Id' => '42'])->assertStatus(404);

        config(['ai_models.studio.enabled' => ['none']]);
        $this->getJson("/api/v1/ai/sessions/{$session->id}/studio-caps", ['X-Company-Id' => '7', 'X-User-Id' => '42'])
            ->assertJsonPath('data.models.0.key', 'auto')->assertJsonCount(1, 'data.models')->assertJsonPath('data.prefs.model', 'auto');
    }

    public function test_ai_tools_follow_role_plan_switch_and_published_tools(): void
    {
        config(['atomic.acl_enabled' => true, 'atomic.company_url' => 'http://company.stub']);
        $billing = BillingFake::install();
        Http::fake(function (ClientRequest $r) {
            return match (true) {
                str_contains($r->url(), '/internal/admin-perm/effective') => Http::response(['permission_level' => str_contains($r->url(), 'user_id=1&') || str_ends_with($r->url(), 'user_id=1') ? 'super_admin' : 'employee']),
                str_contains($r->url(), '/subscription') => Http::response(['status' => 'active', 'is_platform' => false]),
                default => null,
            };
        });
        AiAclGrant::query()->create(['company_id' => 7, 'user_id' => 3, 'role' => 'viewer']);
        AiAclGrant::query()->create(['company_id' => 7, 'user_id' => 4, 'role' => 'editor']);
        $session = $this->studio();
        // R1：会话只给创建人——这里比的是角色，所以每次把会话交给被测的人
        $caps = function (int $user) use ($session): array {
            $session->forceFill(['user_id' => $user])->save();

            return $this->getJson("/api/v1/ai/sessions/{$session->id}/studio-caps", ['X-Company-Id' => '7', 'X-User-Id' => (string) $user])->assertOk()->json('data');
        };

        // 有权限但企业没有已发布的：能建、不能用
        $c = $caps(4);
        $this->assertSame([false, true], [$c['ai_tools']['available'], $c['ai_tools']['can_create']]);
        $this->assertFalse($c['rules']['can_manage']);
        $this->assertTrue($caps(1)['rules']['can_manage']);

        $tool = static fn (array $o) => AiTool::query()->create($o + ['company_id' => 7, 'key' => 't'.random_int(1, 1 << 30), 'name' => 'T', 'description' => '', 'category' => 'custom', 'visibility' => 'company', 'status' => 'published', 'version' => 1, 'draft' => [], 'source' => 'custom', 'created_by' => 4]);
        // 草稿、私有、别的企业的都不算
        $tool(['status' => 'draft', 'version' => 0]);
        $tool(['visibility' => 'private']);
        $tool(['company_id' => 8]);
        $this->assertFalse($caps(4)['ai_tools']['available']);

        $tool([]);
        $this->assertTrue($caps(4)['ai_tools']['available']);
        $viewer = $caps(3)['ai_tools'];
        $this->assertSame([false, false], [$viewer['available'], $viewer['can_create']], '只读成员不能挂工具');
        $this->assertStringContainsString('权限', $viewer['reason']);

        config(['ai_models.studio.ai_tools' => false]);
        $this->assertFalse($caps(1)['ai_tools']['available']);
        config(['ai_models.studio.ai_tools' => true]);

        // 套餐没有
        $billing->company(7, [], ['f_ai_tools' => 0]);
        \Illuminate\Support\Facades\Cache::flush();
        $off = $caps(1)['ai_tools'];
        $this->assertSame([false, false], [$off['available'], $off['can_create']]);
        $this->assertStringContainsString('套餐', $off['reason']);
    }
}
