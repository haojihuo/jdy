<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use App\Models\AiGenTurnEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 工作台里说一句话 → 202 + 对话回合；思考 / 状态 / 结论都在事件流里，刷新页面能接上。
 */
class ChatTurnTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['X-Company-Id' => 7, 'X-User-Id' => 42];

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    /** 工作台会话，目录已确认 */
    private function studioSession(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '做一套采购管理系统', SessionMode::Studio);

        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'purchase',
            'app' => ['name' => '采购管理'],
            'modules' => [['key' => 'supplier', 'name' => '供应商', 'selected' => true]],
        ]), 42);
        $sessions->confirmStage($session, 42);

        $sessions->beginGeneration($session, Stage::Outline);
        $sessions->completeGeneration($session, Stage::Outline, Blueprint::fromArray([
            'app' => ['name' => '采购管理'],
            'columns' => [
                ['key' => 'grp_base', 'name' => '基础数据', 'node_type' => 'group', 'order' => 1],
                ['key' => 'frm_supplier', 'name' => '供应商档案', 'node_type' => 'form', 'parent_key' => 'grp_base', 'order' => 2, 'module' => 'supplier'],
            ],
        ]), 42);
        $sessions->confirmStage($session, 42);

        return $session->refresh();
    }

    /** @return array<int, array{event: string, payload: array}> */
    private function events(string $turnId): array
    {
        return AiGenTurnEvent::query()
            ->where('turn_id', $turnId)
            ->orderBy('seq')
            ->get()
            ->map(fn (AiGenTurnEvent $e): array => ['event' => $e->event, 'payload' => is_array($e->payload_json) ? $e->payload_json : []])
            ->all();
    }

    public function test_question_runs_as_a_turn_with_streamed_intent_thinking(): void
    {
        $session = $this->studioSession();

        // 意图判断（流式，thinking 开头）→ 回答问题
        $this->deepseek
            ->pushJson(['thinking' => '我理解客户是在问供应商档案的用途，这不需要改任何东西，我直接回答。', 'intent' => 'question', 'confidence' => 0.95, 'reason' => '在提问', 'reply' => ''])
            ->pushJson(['reply' => '供应商档案用来登记和你们有往来的供应商，采购订单会从这里选供应商。']);

        $response = $this->postJson('/api/v1/ai/sessions/'.$session->id.'/chat', [
            'text' => '供应商档案这个模块有什么用？',
        ], self::HEADERS);

        $response->assertStatus(202);
        $turn = $response->json('data.turn');
        $this->assertSame('chat', $turn['kind']);
        // QUEUE_CONNECTION=sync：任务已在请求内跑完
        $this->assertSame('done', $turn['status']);

        $events = $this->events($turn['id']);
        $names = array_column($events, 'event');

        $this->assertSame('begin', $names[0]);
        $this->assertSame('done', end($names));
        $this->assertContains('status', $names);
        $this->assertContains('card', $names);

        // 回合结束后增量行会被清掉，思考以消息的形式留下来（刷新页面看到的就是它）
        $thinkingMessage = AiGenMessage::query()->where('session_id', $session->id)->where('kind', 'thinking')->first();
        $this->assertNotNull($thinkingMessage);
        $this->assertStringContainsString('客户提出了「供应商档案这个模块有什么用？」', $thinkingMessage->content, '系统叙述的那句思考');
        $this->assertStringContainsString('我理解客户是在问供应商档案的用途', $thinkingMessage->content, '模型流出来的 thinking');
        $this->assertStringNotContainsString('"intent"', $thinkingMessage->content, 'JSON 正文不该混进思考');
        // 模型那段挂在 intent 这个 scope 下，前端能单独给它打标签
        $scopes = array_column($thinkingMessage->payload_json['scopes'] ?? [], 'scope');
        $this->assertContains('intent', $scopes);

        $done = end($events);
        $this->assertSame('question', $done['payload']['kind']);
        $this->assertNull($done['payload']['resume_stage']);

        // 用户那句话只记了一次（控制器先落、服务复用），回答在它后面
        $userSays = AiGenMessage::query()
            ->where('session_id', $session->id)
            ->where('role', 'user')
            ->where('content', '供应商档案这个模块有什么用？')
            ->orderBy('id')
            ->get();
        $this->assertCount(1, $userSays);

        $reply = AiGenMessage::query()
            ->where('session_id', $session->id)
            ->where('role', 'system')
            ->where('content', 'like', '供应商档案用来登记%')
            ->first();
        $this->assertNotNull($reply);
        $this->assertGreaterThan($userSays->first()->id, $reply->id);

        // 状态行消息排在用户发言之后
        $status = AiGenMessage::query()->where('session_id', $session->id)->where('kind', 'status')->first();
        $this->assertNotNull($status);
        $this->assertGreaterThan($userSays->first()->id, $status->id);
        $this->assertSame('已回答', $status->content);

        // 读接口上回合已经结束，前端刷新不会再订阅
        $view = $this->getJson('/api/v1/ai/sessions/'.$session->id.'/events?after=0', self::HEADERS);
        $view->assertOk();
        $this->assertSame('done', $view->json('data.turn.status'));
    }

    public function test_sync_flag_keeps_the_old_synchronous_shape(): void
    {
        $session = $this->studioSession();

        $this->deepseek
            ->pushJson(['intent' => 'question', 'confidence' => 0.95, 'reason' => '在提问', 'reply' => ''])
            ->pushJson(['reply' => '它用来登记供应商。']);

        $response = $this->postJson('/api/v1/ai/sessions/'.$session->id.'/chat?sync=1', [
            'text' => '供应商档案这个模块有什么用？',
        ], self::HEADERS);

        $response->assertOk();
        $this->assertSame('question', $response->json('data.kind'));
        $this->assertSame('它用来登记供应商。', $response->json('data.reply'));
    }

    public function test_second_chat_while_a_turn_is_running_is_not_started_twice(): void
    {
        $session = $this->studioSession();

        \App\Domain\Generation\Turn\TurnStream::begin($session, 'chat', ['label' => '正在理解您的要求']);

        $response = $this->postJson('/api/v1/ai/sessions/'.$session->id.'/chat', [
            'text' => '再加一个字段',
        ], self::HEADERS);

        $response->assertStatus(202);
        $this->assertFalse($response->json('data.started'));
        $this->assertSame(0, $this->deepseek->remaining());
        $this->assertSame([], $this->deepseek->calls);
    }
}
