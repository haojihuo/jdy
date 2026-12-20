<?php

namespace Tests\Feature;

use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnNarrator;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenMessage;
use App\Models\AiGenSession;
use App\Models\AiGenTurnEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 工作台的澄清 → 复核 → 追问 → 再答 → 目录 这一整条回合链。
 *
 * 队列在测试里是同步的，所以每个 202 返回时回合已经跑完，直接看事件、消息与会话状态。
 */
class ClarifyReviewTurnTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->deepseek->streamChunkChars = 7;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => '42'];
    }

    private function clarifyPayload(): array
    {
        return [
            'thinking' => '您要做的是一套安评机构的客户与项目管理。客户、合同、项目这三块是确定的；我需要问清合同与收款的先后，这决定收款单的结构。',
            'domain' => 'crm',
            'app' => ['name' => '安评项目管理'],
            'summary' => '客户、合同、评价项目一条线管起来。',
            'modules' => [
                ['key' => 'customer', 'name' => '客户管理', 'recommended' => true],
                ['key' => 'contract', 'name' => '合同管理', 'recommended' => true, 'needsApproval' => true],
                ['key' => 'project', 'name' => '评价项目', 'recommended' => true],
            ],
            'questions' => [
                [
                    'key' => 'payment_order',
                    'title' => '合同和首笔款一般是什么先后？',
                    'type' => 'single',
                    'options' => [
                        ['key' => 'contract_first', 'label' => '先合同后打款', 'recommended' => true],
                        ['key' => 'payment_first', 'label' => '先打款后合同'],
                    ],
                ],
            ],
        ];
    }

    private function reviewUnclear(): array
    {
        return [
            'thinking' => '合同与收款的先后两种都选了，但没说清分期收款怎么开票。',
            'clear' => false,
            'unclear_points' => ['分期收款与开票'],
            'follow_up_questions' => [
                [
                    'key' => 'invoice_timing',
                    'title' => '开票一般在什么时候？',
                    'type' => 'multiple',
                    'options' => [
                        ['key' => 'before_pay', 'label' => '收款前先开票', 'recommended' => true],
                        ['key' => 'after_pay', 'label' => '收到款再开票'],
                    ],
                    'why' => '决定收款单和发票是否要分开登记',
                ],
            ],
        ];
    }

    private function reviewClear(): array
    {
        return ['thinking' => '现在都清楚了。', 'clear' => true, 'unclear_points' => [], 'follow_up_questions' => []];
    }

    private function outlinePayload(): array
    {
        return [
            'thinking' => '目录按客户、合同、项目三块分组，合同要走审批。',
            'app' => ['name' => '安评项目管理'],
            'columns' => [
                ['key' => 'grp_customer', 'name' => '客户', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_customer', 'name' => '客户档案', 'node_type' => 'form', 'parent_key' => 'grp_customer', 'module' => 'customer'],
                ['key' => 'grp_contract', 'name' => '合同', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_contract', 'name' => '合同登记', 'node_type' => 'flow_form', 'parent_key' => 'grp_contract', 'module' => 'contract'],
                ['key' => 'frm_receipt', 'name' => '收款单', 'node_type' => 'form', 'parent_key' => 'grp_contract', 'module' => 'contract'],
                ['key' => 'grp_project', 'name' => '项目', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_project', 'name' => '评价项目', 'node_type' => 'form', 'parent_key' => 'grp_project', 'module' => 'project'],
            ],
        ];
    }

    private function createSession(): int
    {
        return $this->withHeaders($this->headers())
            ->postJson('/api/v1/ai/sessions', ['intent_text' => '安评机构的客户与项目管理', 'mode' => 'studio', 'expert_id' => null])
            ->assertCreated()
            ->json('data.id');
    }

    public function test_unclear_review_adds_follow_up_questions_and_clear_review_plans_outline(): void
    {
        $id = $this->createSession();

        // ① 理解需求：202，回合跑完，thinking 从模型输出里拆出来落成消息
        $this->deepseek->pushJson($this->clarifyPayload());

        $response = $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/clarify")
            ->assertStatus(202)
            ->assertJsonPath('data.turn.kind', 'clarify')
            ->assertJsonPath('data.turn.status', 'done');

        $this->assertSame(['payment_order'], array_column($response->json('data.clarify.questions'), 'key'));
        $this->assertSame([], $response->json('data.clarify.follow_up_keys'));

        $thinking = AiGenMessage::query()->where('session_id', $id)->where('kind', 'thinking')->orderByDesc('id')->first();
        $this->assertNotNull($thinking);
        $this->assertStringContainsString('合同与收款的先后', $thinking->content);
        $this->assertStringNotContainsString('"domain"', $thinking->content, 'thinking 里不该混进 JSON');

        $statusLines = AiGenMessage::query()->where('session_id', $id)->where('kind', 'status')->first()->payload_json['lines'];
        $this->assertSame('understand', $statusLines[0]['key']);
        $this->assertSame('需求理解完成', $statusLines[0]['text'], '结束时「正在理解」应改成完成文案');
        $this->assertSame(TurnNarrator::NO_EXPERT, $statusLines[1]['text']);
        $this->assertSame('done', $statusLines[0]['state']);

        // ② 两个「单选」答案一起提交并确认：复核说还不明确 → 追问卡，会话留在澄清阶段
        $this->deepseek->pushJson($this->reviewUnclear());

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/clarify/answers", [
                'selected_module_keys' => ['customer', 'contract', 'project'],
                'answers' => ['payment_order' => ['contract_first', 'payment_first']],
                'confirm' => true,
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.turn.kind', 'review')
            ->assertJsonPath('data.turn.status', 'done')
            ->assertJsonPath('data.clarify.follow_up_keys', ['invoice_timing']);

        $session = AiGenSession::query()->findOrFail($id);
        $this->assertSame(Stage::Clarify, $session->stage);
        $this->assertSame(2, $session->clarify_round, '第一轮问卷 + 一轮追问 = 第 2 轮');

        $events = AiGenTurnEvent::query()->where('session_id', $id)->orderBy('id')->get();
        $cards = $events->where('event', 'card')->pluck('payload_json.kind')->all();
        $this->assertContains('follow_up', $cards);

        $reviewThinking = AiGenMessage::query()->where('session_id', $id)->where('kind', 'thinking')->orderByDesc('id')->first();
        $this->assertStringContainsString('用户已回答 1 题', $reviewThinking->content);
        $this->assertStringContainsString('没说清分期收款怎么开票', $reviewThinking->content, '模型的复核思考要进来');
        $this->assertStringContainsString('在分期收款与开票处可能还不明确', $reviewThinking->content);

        $this->assertNotNull(AiGenMessage::query()->where('session_id', $id)->where('kind', 'say')->where('content', TurnNarrator::FOLLOW_UP_READY)->first());

        // 复核提示词要带上客户的回答
        $reviewCall = $this->deepseek->calls[count($this->deepseek->calls) - 1];
        $this->assertStringContainsString('先合同后打款、先打款后合同', $reviewCall['messages'][1]['content']);

        // ③ 回答追问（带一个自填）→ 复核明确 → 同一回合里接着规划目录
        $this->deepseek->pushJson($this->reviewClear())->pushJson($this->outlinePayload());

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/clarify/answers", [
                'selected_module_keys' => ['customer', 'contract', 'project'],
                'answers' => [
                    'payment_order' => ['contract_first', 'payment_first'],
                    'invoice_timing' => ['before_pay', 'custom:年底统一开'],
                ],
                'confirm' => true,
            ])
            ->assertStatus(202)
            ->assertJsonPath('data.turn.status', 'done');

        $session->refresh();
        $this->assertSame(Stage::Outline, $session->stage);

        $reviewCall = $this->deepseek->calls[count($this->deepseek->calls) - 2];
        $this->assertStringContainsString('自填：年底统一开', $reviewCall['messages'][1]['content'], '自填答案要进复核提示词');

        $events = AiGenTurnEvent::query()->where('session_id', $id)->orderBy('id')->get();
        $kinds = $events->pluck('event')->all();
        $this->assertContains('json_start', $kinds, '目录 JSON 应当以流的形式推出去');
        $this->assertContains('json_end', $kinds);
        $this->assertSame('outline', $events->firstWhere('event', 'json_start')->payload_json['key']);

        $say = AiGenMessage::query()->where('session_id', $id)->where('kind', 'say')->orderByDesc('id')->first();
        $this->assertSame(TurnNarrator::OUTLINE_READY, $say->content);

        $lastThinking = AiGenMessage::query()->where('session_id', $id)->where('kind', 'thinking')->orderByDesc('id')->first();
        $this->assertStringContainsString(TurnNarrator::requirementsClear(), $lastThinking->content);
        $this->assertStringContainsString('合同要走审批', $lastThinking->content, '目录阶段模型的 thinking 也要进来');

        // 流式调用确实发生了（thinking 是边收边拆的，不是事后从 JSON 里抠的）
        $this->assertNotEmpty($this->deepseek->streamCalls);
    }

    public function test_second_call_while_turn_is_running_is_idempotent(): void
    {
        $id = $this->createSession();
        $session = AiGenSession::query()->findOrFail($id);

        $running = \App\Domain\Generation\Turn\TurnStream::begin($session, 'clarify', ['label' => '理解需求']);

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/clarify")
            ->assertStatus(202)
            ->assertJsonPath('data.started', false)
            ->assertJsonPath('data.turn.id', $running->id);

        $this->assertSame([], $this->deepseek->calls, '已有回合在跑时不该再调模型');
    }

    public function test_sync_flag_keeps_the_old_synchronous_contract(): void
    {
        $id = $this->createSession();
        $this->deepseek->pushJson($this->clarifyPayload());

        $this->withHeaders($this->headers())
            ->postJson("/api/v1/ai/sessions/{$id}/clarify?sync=1")
            ->assertOk()
            ->assertJsonPath('data.clarify.app.name', '安评项目管理');

        $this->assertNull(AiGenSession::query()->findOrFail($id)->turn_json);
    }
}
