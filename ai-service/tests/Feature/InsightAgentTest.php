<?php

namespace Tests\Feature;

use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Insight\Semantic\SemanticCardBuilder;
use App\Models\AiFormSemantic;
use App\Models\AiGenSession;
use App\Models\AiInsightTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 问数端到端：模型思考 → 调工具 → 再思考 → 回答；reasoning_content 回传；数字守卫；SSE 帧；历史回灌。
 */
class InsightAgentTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();
        $this->deepseek = new FakeDeepSeekClient;
        $this->deepseek->streamChunkChars = 50;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
        config(['atomic.forms_url' => 'http://forms.test', 'atomic.company_url' => 'http://company.test']);
    }

    private function headers(): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    private function publishedSystem(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '生产管理', SessionMode::Studio);
        $session->update([
            'stage' => Stage::Done->value,
            'phase' => SessionPhase::Published->value,
            'target_system_app_id' => 18,
            'published_blueprint_id' => 1,
        ]);

        $field = static fn (string $id, string $code, string $label, string $type, array $settings = []): array => ['id' => $id, 'parentId' => null, 'code' => $code, 'label' => $label, 'type' => $type, 'required' => false, 'specialSettings' => $settings];
        $card = (new SemanticCardBuilder)->build(['key' => 'frm_daily', 'name' => '生产日报', 'node_type' => 'form', 'description' => '每天的产出'], [
            $field('f1', 'report_date', '报工日期', 'date_time'),
            $field('f2', 'line', '产线', 'select', ['options' => [['label' => '一线'], ['label' => '二线']]]),
            $field('f3', 'qty', '合格数量', 'number'),
        ]);
        AiFormSemantic::query()->create([
            'company_id' => 7, 'system_app_id' => 18, 'column_id' => 102, 'definition_id' => 502, 'column_key' => 'frm_daily',
            'name' => '生产日报', 'node_type' => 'form', 'card' => $card, 'source' => 'generated', 'fingerprint' => 'x', 'stale' => false,
        ]);

        return $session->refresh();
    }

    private function fakeForms(): void
    {
        Http::fake([
            'company.test/*' => Http::response(['data_scope' => 'manage_all', 'created_by_user_ids' => null, 'can_read' => true]),
            'forms.test/api/v1/forms/instances/query' => Http::response(['items' => [], 'pagination' => ['total' => 0]]),
            'forms.test/api/v1/internal/forms/dashboard-query/aggregate' => Http::response([
                'categories' => ['一线', '二线'], 'periods' => [],
                'series' => [['fieldId' => 'qty', 'name' => '产量', 'aggregation' => 'sum', 'values' => [320, 180]]],
                'totals' => ['qty' => 500], 'comparison' => ['mode' => 'none'],
            ]),
        ]);
    }

    public function test_agent_calls_tools_then_answers_and_persists_turn_with_reasoning(): void
    {
        $this->publishedSystem();
        $this->fakeForms();

        $this->deepseek
            ->pushAgentTurn('用户问今天的产量，先看有哪些表单。', [['name' => 'list_forms', 'arguments' => []]])
            ->pushAgentTurn('生产日报有合格数量，按今天查，顺便按产线分组。', [
                ['name' => 'resolve_time', 'arguments' => ['phrase' => '今天']],
                ['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum', 'name' => '产量']], 'dimensions' => [['field' => 'line']], 'time' => ['start' => date('Y-m-d'), 'end' => date('Y-m-d')]]],
            ])
            ->pushAgentTurn('拿到数据了，总结。', [], "## 今天共生产 **500** 件\n\n| 产线 | 产量 |\n|---|---|\n| 一线 | 320 |\n| 二线 | 180 |\n\n建议：关注二线产能。");

        $create = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers());
        $create->assertCreated();
        $sessionId = $create->json('data.id');

        $response = $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '今天生产了多少件'], $this->headers());
        $response->assertOk();

        $turn = $response->json('data');
        $this->assertSame('done', $turn['status']);
        $this->assertStringContainsString('500', $turn['answer_md']);
        $this->assertStringContainsString('先看有哪些表单', $turn['reasoning']);
        $this->assertSame(['list_forms', 'resolve_time', 'aggregate'], array_column($turn['steps'], 'tool'));
        $this->assertSame('正在统计「生产日报」', $turn['steps'][2]['title']);
        $this->assertSame('生产日报：全部数据', $turn['scope_label']);
        // 依据只留取数步骤
        $this->assertSame(['aggregate'], array_column($turn['evidence'], 'tool'));

        // 三次模型调用；第二次起 assistant 消息必须带 reasoning_content 与 tool_calls，并跟着 tool 消息
        $this->assertCount(3, $this->deepseek->agentCalls);
        $second = $this->deepseek->agentCalls[1]['messages'];
        $assistant = $second[count($second) - 2];
        $tool = $second[count($second) - 1];
        $this->assertSame('assistant', $assistant['role']);
        $this->assertSame('用户问今天的产量，先看有哪些表单。', $assistant['reasoning_content']);
        $this->assertSame('list_forms', $assistant['tool_calls'][0]['function']['name']);
        $this->assertSame('tool', $tool['role']);
        $this->assertSame($assistant['tool_calls'][0]['id'], $tool['tool_call_id']);
        $this->assertStringContainsString('生产日报', $tool['content']);

        // 系统提示词里有今天日期、表单清单与「禁止反问」
        $system = $this->deepseek->agentCalls[0]['messages'][0]['content'];
        $this->assertStringContainsString('frm_daily「生产日报」', $system);
        $this->assertStringContainsString('绝不反问', $system);
        $this->assertNotEmpty($this->deepseek->agentCalls[0]['tools']);

        // 会话标题取自第一问
        $show = $this->getJson("/api/v1/ai/insight/sessions/{$sessionId}", $this->headers());
        $show->assertOk()->assertJsonPath('data.title', '今天生产了多少件')->assertJsonPath('data.turn_count', 1);
        $this->assertCount(1, $show->json('data.turns'));

        Http::assertSent(fn (Request $r): bool => str_contains($r->url(), 'dashboard-query/aggregate') && $r->data()['definition_id'] === 502);
    }

    public function test_second_turn_replays_history_with_reasoning_only(): void
    {
        $this->publishedSystem();
        $this->fakeForms();

        $this->deepseek
            ->pushAgentTurn('r1', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum']]]]])
            ->pushAgentTurn('r1b', [], '一共 500 件。')
            ->pushAgentTurn('r2', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum']], 'dimensions' => [['field' => 'line']]]]])
            ->pushAgentTurn('r2b', [], '一线 320，二线 180。');

        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->json('data.id');
        $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '一共多少'], $this->headers())->assertOk();
        $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '按产线呢'], $this->headers())->assertOk();

        $third = $this->deepseek->agentCalls[2]['messages'];
        $roles = array_column($third, 'role');
        // system, 上一轮 user, 上一轮 assistant（带 reasoning，不带 tool_calls / tool 消息）, 本轮 user
        $this->assertSame(['system', 'user', 'assistant', 'user'], $roles);
        $this->assertSame('一共 500 件。', $third[2]['content']);
        $this->assertSame('r1r1b', str_replace(["\n"], '', $third[2]['reasoning_content']));
        $this->assertArrayNotHasKey('tool_calls', $third[2]);
        $this->assertSame('按产线呢', $third[3]['content']);
    }

    public function test_structured_blocks_are_backfilled_from_tool_results(): void
    {
        $this->publishedSystem();
        $this->fakeForms();

        // 模型在块里把二线抄成了 190，还给了一个图表；落库的回答必须是工具里的 180，图表要带上数据
        $this->deepseek
            ->pushAgentTurn('查产线', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum', 'name' => '产量']], 'dimensions' => [['field' => 'line']]]]])
            ->pushAgentTurn('写回答', [], "今天共生产 500 件，一线占 64%，比上月多 77 件。\n\n### 数据\n\n```jdy:kpi\n{\"items\":[{\"label\":\"产量\",\"value\":500,\"unit\":\"件\"}]}\n```\n\n```jdy:table\n{\"step\":1,\"title\":\"各产线产量\",\"columns\":[\"产线\",\"产量\"],\"rows\":[[\"一线\",320],[\"二线\",190]]}\n```\n\n```jdy:chart\n{\"step\":1,\"type\":\"pie\",\"series\":[\"产量\"]}\n```\n\n### 建议\n- 关注二线。");

        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->json('data.id');
        $turn = $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '今天各产线产量'], $this->headers())->json('data');

        $this->assertSame('done', $turn['status']);

        // 工具结果最前面带了步骤号，模型据此引用
        $toolMsg = $this->deepseek->agentCalls[1]['messages'];
        $toolContent = json_decode($toolMsg[count($toolMsg) - 1]['content'], true);
        $this->assertSame(1, $toolContent['step']);

        preg_match('/```jdy:table\n(.*?)\n```/s', $turn['answer_md'], $m);
        $table = json_decode($m[1], true);
        $this->assertTrue($table['verified']);
        $this->assertSame([['一线', 320], ['二线', 180]], $table['rows'], '模型抄错的 190 被工具里的 180 替掉');
        $this->assertSame(['合计', 500], $table['total']);
        $this->assertSame('生产日报', $table['source']['form']);

        preg_match('/```jdy:chart\n(.*?)\n```/s', $turn['answer_md'], $m);
        $chart = json_decode($m[1], true);
        $this->assertSame('pie', $chart['type']);
        $this->assertSame([['一线', 320], ['二线', 180]], $chart['data']['rows']);

        preg_match('/```jdy:kpi\n(.*?)\n```/s', $turn['answer_md'], $m);
        $this->assertTrue(json_decode($m[1], true)['items'][0]['verified']);

        $this->assertSame(1, $turn['verification']['fixed_cells']);
        $this->assertTrue($turn['verification']['has_blocks']);
        $this->assertSame(['77'], $turn['verification']['unverified_numbers'], '64% = 320/500 是能推出来的占比；77 没有出处，记下但不改');
        $this->assertStringContainsString('### 建议', $turn['answer_md']);

        // 回灌历史的 assistant 内容是精简版（图表只留标题）
        $this->assertStringContainsString('[图表：生产日报 · 按产线（数据同第 1 步）]', $turn['answer_md'] === '' ? '' : (string) \App\Models\AiInsightTurn::query()->find($turn['id'])->messages[1]['content']);
    }

    public function test_numeric_guard_forces_a_query_when_model_answers_without_tools(): void
    {
        $this->publishedSystem();
        $this->fakeForms();

        $this->deepseek
            ->pushAgentTurn('直接答吧', [], '今天大概生产了 480 件。')
            ->pushAgentTurn('被要求去查', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum']]]]])
            ->pushAgentTurn('查到了', [], '今天实际生产 500 件。');

        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->json('data.id');
        $turn = $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '今天生产多少'], $this->headers())->json('data');

        $this->assertSame('今天实际生产 500 件。', $turn['answer_md']);
        $this->assertCount(3, $this->deepseek->agentCalls);
        $guard = $this->deepseek->agentCalls[1]['messages'];
        $this->assertStringContainsString('没有查询任何数据', $guard[count($guard) - 1]['content']);
    }

    public function test_silent_round_with_only_reasoning_is_nudged_to_answer(): void
    {
        $this->publishedSystem();
        $this->fakeForms();

        $this->deepseek
            ->pushAgentTurn('先查一下', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum']]]]])
            ->pushAgentTurn('想了很久却没写正文……', [], '')
            ->pushAgentTurn('好，直接答', [], '合计 500 件。');

        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->json('data.id');
        $turn = $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '合计'], $this->headers())->json('data');

        $this->assertSame('done', $turn['status']);
        $this->assertSame('合计 500 件。', $turn['answer_md']);
        $this->assertCount(3, $this->deepseek->agentCalls);
        $nudge = $this->deepseek->agentCalls[2]['messages'];
        $this->assertStringContainsString('只有思考没有给出回答', $nudge[count($nudge) - 1]['content']);
    }

    public function test_tool_errors_are_fed_back_and_the_model_recovers(): void
    {
        $this->publishedSystem();
        $this->fakeForms();

        $this->deepseek
            ->pushAgentTurn('试试', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'nope', 'aggregation' => 'sum']]]]])
            ->pushAgentTurn('字段不对，换 qty', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum']]]]])
            ->pushAgentTurn('好了', [], '合计 500。');

        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->json('data.id');
        $turn = $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '合计'], $this->headers())->json('data');

        $this->assertSame('done', $turn['status']);
        $this->assertSame(['failed', 'done'], array_column($turn['steps'], 'status'));
        $toolMsg = $this->deepseek->agentCalls[1]['messages'];
        $this->assertStringContainsString('不存在', $toolMsg[count($toolMsg) - 1]['content']);
    }

    public function test_stream_emits_sse_frames_in_order(): void
    {
        $this->publishedSystem();
        $this->fakeForms();

        $this->deepseek
            ->pushAgentTurn('想一想', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum']]]]])
            ->pushAgentTurn('', [], '合计 500 件。');

        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->json('data.id');

        $response = $this->post("/api/v1/ai/insight/sessions/{$sessionId}/chat/stream", ['question' => '合计'], $this->headers());
        $body = $response->streamedContent();

        $this->assertStringStartsWith('text/event-stream', (string) $response->headers->get('Content-Type'));
        $events = [];
        foreach (explode("\n\n", trim($body)) as $frame) {
            if (preg_match('/^event: (\w+)/m', $frame, $m)) {
                $events[] = $m[1];
            }
        }
        $this->assertSame('turn', $events[0]);
        $this->assertContains('thinking', $events);
        $this->assertSame(['running', 'done'], array_values(array_map(
            static fn (string $frame): string => json_decode(substr($frame, strpos($frame, 'data: ') + 6), true)['status'],
            array_values(array_filter(explode("\n\n", trim($body)), static fn (string $f): bool => str_starts_with($f, 'event: step'))),
        )));
        $this->assertContains('answer', $events);
        $this->assertContains('evidence', $events);
        $this->assertSame('done', end($events));

        $this->assertSame(1, AiInsightTurn::query()->where('status', 'done')->count());
    }

    public function test_fast_intent_runs_without_thinking_and_suggests_follow_ups(): void
    {
        $this->publishedSystem();
        $this->fakeForms();

        $this->deepseek
            ->pushAgentTurn('', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum', 'name' => '产量']], 'dimensions' => [['field' => 'line']], 'time' => ['start' => date('Y-m-d'), 'end' => date('Y-m-d')]]]])
            ->pushAgentTurn('', [], "今天共 500 件，一线最多。\n\n```jdy:table\n{\"step\":1,\"columns\":[\"产线\",\"产量\"]}\n```");

        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->json('data.id');
        $turn = $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '今天各产线产量多少'], $this->headers())->json('data');

        // 「多少」→ 快速查数：不开思考、低 effort、小 token 上限；系统提示词末尾带模式说明
        $options = $this->deepseek->agentCalls[0]['options'];
        $this->assertFalse($options['thinking']);
        $this->assertSame('low', $options['reasoning_effort']);
        $this->assertSame(4096, $options['max_tokens']);
        $this->assertStringContainsString('本轮模式：快速查数', $this->deepseek->agentCalls[0]['messages'][0]['content']);
        $this->assertSame('lookup', $turn['intent']);

        // 追问建议：最大那组的明细 / 和昨天比 / 升级成分析
        $this->assertSame(['「一线」这个产线的明细有哪些？', '和昨天比怎么样？', '帮我分析一下原因，有什么建议？'], $turn['follow_ups']);

        // 数字溯源：叙述里的 500 来自第 1 步；口径卡拿得到那一步的表与时间
        $this->assertSame([['text' => '500', 'step' => 1]], $turn['verification']['traced']);
        $this->assertSame('生产日报', $turn['verification']['sources'][1]['form']);
    }

    public function test_analysis_intent_keeps_thinking_on(): void
    {
        $this->publishedSystem();
        $this->fakeForms();
        $this->deepseek->pushAgentTurn('想', [], '聊聊而已。');

        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->json('data.id');
        $turn = $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '为什么二线产量一直上不去'], $this->headers())->json('data');

        $options = $this->deepseek->agentCalls[0]['options'];
        $this->assertTrue($options['thinking']);
        $this->assertSame('high', $options['reasoning_effort']);
        $this->assertSame('analysis', $turn['intent']);
    }

    public function test_cancel_stops_the_turn_and_keeps_partial_results(): void
    {
        $this->publishedSystem();
        $this->fakeForms();

        $this->deepseek
            ->pushAgentTurn('先查', [['name' => 'aggregate', 'arguments' => ['form_key' => 'frm_daily', 'metrics' => [['field' => 'qty', 'aggregation' => 'sum']]]]])
            ->pushAgentTurn('写回答', [], '今天共 500 件，其中一线 320 件……后面还有很多分析。')
            ->pushAgentTurn('不该走到这里', [], '多余的一轮');

        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->json('data.id');

        // 工具跑完（step done）那一刻用户点了停止：打 cancel 接口
        $cancelled = false;
        $service = app(\App\Insight\InsightService::class);
        $session = \App\Models\AiInsightSession::query()->findOrFail($sessionId);
        $events = [];
        $midway = null;
        $turn = $service->ask($session, '今天产量', function (string $event, array $payload) use (&$cancelled, &$events, &$midway, $service, $session): void {
            $events[] = $event;
            if ($event === 'step' && ($payload['status'] ?? '') === 'done' && ! $cancelled) {
                $cancelled = true;
                $running = $service->findTurn($session, (int) \App\Models\AiInsightTurn::query()->latest('id')->value('id'));
                // 边跑边落库：SSE 断了轮询 GET turn 也能看到意图和已完成的步骤
                $midway = $service->presentTurn($running->refresh());
                $service->cancel($running);
            }
        });

        $this->assertSame('running', $midway['status']);
        $this->assertSame('analysis', $midway['intent'], '「今天产量」没有查数关键词，走默认分析');
        $this->assertSame(['aggregate'], array_column($midway['steps'], 'tool'));
        $this->assertSame('done', $midway['steps'][0]['status']);

        $this->assertSame('cancelled', $turn->status);
        $this->assertSame('cancelled', end($events));
        $this->assertNotContains('done', $events);
        // 工具那一步已经记下，模型没有再被调用第二次写回答
        $this->assertSame(['aggregate'], array_column($turn->steps, 'tool'));
        $this->assertCount(1, $this->deepseek->agentCalls);
        $this->assertNull($turn->error);
        $this->assertFalse(\Illuminate\Support\Facades\Cache::has(\App\Insight\InsightService::cancelKey((int) $turn->id)));

        // 停掉的轮次不进下一轮的历史
        $this->deepseek->pushAgentTurn('', [], '新的一轮。');
        $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/chat", ['question' => '你好'], $this->headers())->assertOk();
        $roles = array_column($this->deepseek->agentCalls[1]['messages'], 'role');
        $this->assertSame(['system', 'user'], $roles);
    }

    public function test_cancel_endpoint_marks_running_turn_cancelled(): void
    {
        $this->publishedSystem();
        $sessionId = $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->json('data.id');
        $turn = \App\Models\AiInsightTurn::query()->create(['session_id' => $sessionId, 'company_id' => 7, 'user_id' => 42, 'question' => 'q', 'status' => 'running']);

        $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/turns/{$turn->id}/cancel", [], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        $this->assertTrue(\Illuminate\Support\Facades\Cache::has(\App\Insight\InsightService::cancelKey((int) $turn->id)));

        // 已完成的轮次不受影响
        $turn->update(['status' => 'done']);
        $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/turns/{$turn->id}/cancel", [], $this->headers())
            ->assertOk()
            ->assertJsonPath('data.status', 'done');
        $this->postJson("/api/v1/ai/insight/sessions/{$sessionId}/turns/99999/cancel", [], $this->headers())->assertNotFound();

        // 单轮查询（SSE 断了之后前端靠它轮询）
        $this->getJson("/api/v1/ai/insight/sessions/{$sessionId}/turns/{$turn->id}", $this->headers())
            ->assertOk()
            ->assertJsonPath('data.id', $turn->id)
            ->assertJsonPath('data.status', 'done');
        $this->getJson("/api/v1/ai/insight/sessions/{$sessionId}/turns/99999", $this->headers())->assertNotFound();
    }

    public function test_viewer_can_ask_but_cannot_refresh_semantics(): void
    {
        config(['atomic.acl_enabled' => true, 'atomic.company_url' => 'http://company.test']);
        $this->publishedSystem();

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/internal/admin-perm/effective')) {
                return Http::response(['permission_level' => 'employee']);
            }
            if (str_contains($request->url(), '/companies/me/subscription')) {
                return Http::response(['status' => 'active', 'is_platform' => false]);
            }

            return Http::response(['data_scope' => 'self', 'created_by_user_ids' => [42], 'can_read' => true]);
        });
        \App\Models\AiAclGrant::query()->create(['company_id' => 7, 'user_id' => 42, 'role' => 'viewer']);

        $this->postJson('/api/v1/ai/insight/sessions', ['system_app_id' => 18], $this->headers())->assertCreated();
        $this->postJson('/api/v1/ai/insight/systems/18/semantics/refresh', [], $this->headers())->assertForbidden();
        $this->getJson('/api/v1/ai/insight/systems/18/semantics', $this->headers())->assertOk();
    }
}
