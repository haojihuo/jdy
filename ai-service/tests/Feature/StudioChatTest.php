<?php

namespace Tests\Feature;

use App\Billing\PlanLimitClient;
use App\Billing\QuotaReservations;
use App\Domain\Attachments\AiSessionAttachment;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\SessionExpert;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnStream;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Jobs\ImportBlueprintJob;
use App\Jobs\RunChatJob;
use App\Jobs\RunClarifyJob;
use App\Models\AiExpert;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use App\Models\AiGenTurnEvent;
use App\Publish\BlueprintImporter;
use App\Publish\BlueprintSyncer;
use App\Publish\ImportOutcome;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Mockery;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * AI 工作台重做 · B1（契约 30 · 2.1、2.2）：空白会话、改名、统一发送。
 * 队列在测试里是同步的；要看「回合还在跑」就 Queue::fake，任务不执行、回合一直是 running。
 */
class StudioChatTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();
        ModelHealth::forgetMemo();
        Storage::fake('local');
        Sleep::fake();
        config(['ai_models.providers.kimi.api_key' => '', 'ai_models.providers.zhipu.api_key' => '']);
        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    /** @return array<string, string> */
    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    private function blank(int $company = 7, int $user = 42): int
    {
        return (int) $this->postJson('/api/v1/ai/sessions', ['blank' => true], $this->headers($company, $user))->json('data.id');
    }

    private function send(int $session, array $body, int $company = 7)
    {
        return $this->postJson("/api/v1/ai/sessions/{$session}/chat?async=1", $body, $this->headers($company));
    }

    private function paste(int $session, string $text = "编号\n名称", int $company = 7): int
    {
        return (int) $this->postJson("/api/v1/ai/sessions/{$session}/attachments", [
            'filename' => '粘贴的文字-101010.txt', 'content_base64' => base64_encode($text), 'origin' => 'paste',
        ], $this->headers($company))->assertStatus(201)->json('data.id');
    }

    private function clarifyPayload(): array
    {
        return [
            'thinking' => '要做的是采购管理。', 'domain' => 'purchase', 'app' => ['name' => '采购管理'], 'summary' => '采购一条线。',
            'modules' => [
                ['key' => 'supplier', 'name' => '供应商', 'recommended' => true],
                ['key' => 'order', 'name' => '采购订单', 'recommended' => true],
                ['key' => 'stock', 'name' => '入库', 'recommended' => true],
            ],
            'questions' => [[
                'key' => 'approve', 'title' => '采购单要审批吗？', 'type' => 'single',
                'options' => [['key' => 'yes', 'label' => '要', 'recommended' => true], ['key' => 'no', 'label' => '不要']],
            ]],
        ];
    }

    private function outlinePayload(): array
    {
        return [
            'thinking' => '按供应商分组。', 'app' => ['name' => '采购管理平台'],
            'columns' => [
                ['key' => 'grp_base', 'name' => '基础数据', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_supplier', 'name' => '供应商档案', 'node_type' => 'form', 'parent_key' => 'grp_base', 'module' => 'supplier'],
                ['key' => 'grp_order', 'name' => '采购', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_order', 'name' => '采购订单', 'node_type' => 'flow_form', 'parent_key' => 'grp_order', 'module' => 'order'],
                ['key' => 'frm_stock', 'name' => '入库单', 'node_type' => 'form', 'parent_key' => 'grp_order', 'module' => 'stock'],
            ],
        ];
    }

    /** 目录已确认的工作台会话 */
    private function outlined(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '做一套采购管理系统', SessionMode::Studio);
        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'purchase', 'app' => ['name' => '采购管理'],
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

    // ---------- 空白会话、改名 ----------

    public function test_blank_session_is_reused_until_touched(): void
    {
        $first = $this->postJson('/api/v1/ai/sessions', ['blank' => true], $this->headers())
            ->assertStatus(201)
            ->assertJsonPath('data.is_blank', true)
            ->assertJsonPath('data.mode', 'studio')
            ->assertJsonPath('data.system_name', '未命名系统')
            ->assertJsonPath('data.intent_text', '')
            ->json('data.id');

        $this->postJson('/api/v1/ai/sessions', ['blank' => true], $this->headers())->assertStatus(200)->assertJsonPath('data.id', $first);
        $this->assertNotSame($first, $this->blank(7, 43), '别人的空白会话不共用');
        $this->assertNotSame($first, $this->blank(8, 42), '别的企业不共用');
        $this->assertCount(0, $this->deepseek->calls, '建空白会话不调模型');

        // 传过附件就算动过
        $this->paste($first);
        $second = $this->blank();
        $this->assertNotSame($first, $second);

        // 改过名也算动过
        $this->putJson("/api/v1/ai/sessions/{$second}/name", ['name' => '我的系统'], $this->headers())->assertOk();
        $this->assertNotSame($second, $this->blank());
    }

    public function test_normal_session_still_needs_intent_text(): void
    {
        $this->postJson('/api/v1/ai/sessions', ['mode' => 'studio'], $this->headers())->assertStatus(422);
        $this->postJson('/api/v1/ai/sessions', ['intent_text' => '做一个采购系统', 'mode' => 'wizard'], $this->headers())
            ->assertStatus(201)->assertJsonPath('data.is_blank', false)->assertJsonPath('data.system_name', null);
    }

    public function test_rename_validates_and_is_company_scoped(): void
    {
        $id = $this->blank();
        $this->putJson("/api/v1/ai/sessions/{$id}/name", ['name' => "  \u{200B} "], $this->headers())->assertStatus(422);
        $this->putJson("/api/v1/ai/sessions/{$id}/name", ['name' => str_repeat('名', 51)], $this->headers())->assertStatus(422);
        $this->putJson("/api/v1/ai/sessions/{$id}/name", ['name' => '偷改'], $this->headers(8))->assertStatus(404);
        $this->putJson("/api/v1/ai/sessions/{$id}/name", ['name' => " 采购\u{202E}系统 "], $this->headers())
            ->assertOk()->assertJsonPath('data.system_name', '采购系统')->assertJsonPath('data.name_locked', true);
    }

    public function test_ai_names_the_system_only_when_user_has_not(): void
    {
        $sessions = app(SessionService::class);
        $outline = Blueprint::fromArray(['app' => ['name' => '智慧采购'], 'columns' => []]);

        $auto = $sessions->createBlank(7, 42);
        $auto->update(['intent_text' => '采购']);
        $sessions->completeGeneration($auto, Stage::Outline, $outline, 42);
        $this->assertSame('智慧采购', $auto->refresh()->system_name);
        $this->assertFalse($auto->name_locked);

        $mine = $sessions->rename($sessions->createBlank(7, 42), '老王的系统');
        $record = $sessions->completeGeneration($mine, Stage::Outline, $outline, 42);
        $this->assertSame('老王的系统', $mine->refresh()->system_name);
        $this->assertSame('老王的系统', $record->blueprint_json['app']['name'], '建系统用的名字跟着用户的');

        // 老会话：没有系统名的照旧为空，自己填过名字的照旧
        $old = $sessions->create(7, 42, '做采购', SessionMode::Studio);
        $sessions->completeGeneration($old, Stage::Outline, $outline, 42);
        $this->assertNull($old->refresh()->system_name);
        $named = $sessions->create(7, 42, '做采购', SessionMode::Studio, '甲方采购');
        $record = $sessions->completeGeneration($named, Stage::Outline, $outline, 42);
        $this->assertSame('甲方采购', $named->refresh()->system_name);
        $this->assertSame('智慧采购', $record->blueprint_json['app']['name']);
    }

    // ---------- 首句即需求 ----------

    public function test_first_message_becomes_the_requirement_and_opens_the_clarify_turn(): void
    {
        $id = $this->blank();
        $this->deepseek->pushJson($this->clarifyPayload());

        $res = $this->send($id, ['text' => '做一套采购管理系统', 'client_id' => 'c-1'])->assertStatus(202)
            ->assertJsonPath('data.started', true)
            ->assertJsonPath('data.turn.message', null)
            ->assertJsonPath('data.turn.kind', 'clarify')
            ->assertJsonPath('data.turn.status', 'done')
            ->assertJsonPath('data.session.is_blank', false)
            ->assertJsonPath('data.session.intent_text', '做一套采购管理系统')
            ->assertJsonPath('data.message.content', '做一套采购管理系统')
            ->assertJsonPath('data.message.client_id', 'c-1');

        $turn = $res->json('data.turn.id');
        $this->assertSame($turn, $res->json('data.message.turn_id'));
        $this->assertNotNull(AiGenSession::query()->find($id)->routing_json, '首句话之后才匹配专家');

        $messages = $this->getJson("/api/v1/ai/sessions/{$id}/messages?conversation=1", $this->headers())->json('data');
        $this->assertSame('做一套采购管理系统', $messages[0]['content']);
        $this->assertSame([$turn], array_values(array_unique(array_column($messages, 'turn_id'))), '这一回合的每条消息都带 turn_id');

        // 补充一句 → 重新理解，并且并进需求，后面的目录阶段看得到
        $this->deepseek->pushJson($this->clarifyPayload());
        $this->send($id, ['text' => '还要管合同', 'client_id' => 'c-2'])->assertStatus(202)->assertJsonPath('data.turn.kind', 'clarify')->assertJsonPath('data.turn.status', 'done');
        $this->assertStringContainsString('还要管合同', AiGenSession::query()->find($id)->intent_text);
        $last = end($this->deepseek->calls);
        $this->assertStringContainsString('还要管合同', json_encode($last['messages'], JSON_UNESCAPED_UNICODE));

        // 「按推荐来」→ 采用推荐答案、复核、规划目录；「未命名系统」换成 AI 起的名
        $this->deepseek->pushJson(['thinking' => '清楚了。', 'clear' => true, 'unclear_points' => [], 'follow_up_questions' => []])->pushJson($this->outlinePayload());
        $this->send($id, ['text' => '就按推荐的来吧。', 'client_id' => 'c-3'])->assertStatus(202)
            ->assertJsonPath('data.turn.kind', 'review')->assertJsonPath('data.turn.status', 'done')
            ->assertJsonPath('data.session.phase', 'clarified')
            ->assertJsonPath('data.session.system_name', '采购管理平台');
        $this->assertStringNotContainsString('按推荐', AiGenSession::query()->find($id)->intent_text);
    }

    public function test_attachments_only_first_message(): void
    {
        $id = $this->blank();
        $a = $this->paste($id, '字段：物料名称、数量');
        $this->deepseek->pushJson($this->clarifyPayload());

        $this->send($id, ['attachment_ids' => [$a], 'client_id' => 'x'])->assertStatus(202)
            ->assertJsonPath('data.session.intent_text', '按附件搭建系统')
            ->assertJsonPath('data.message.attachments.0.id', $a)
            ->assertJsonPath('data.message.attachments.0.kind', 'paste')
            ->assertJsonPath('data.message.attachments.0.message_id', AiSessionAttachment::query()->find($a)->message_id)
            ->assertJsonPath('data.turn.status', 'done');
        $this->assertNotNull(AiSessionAttachment::query()->find($a)->message_id);

        $this->send($this->blank(), ['client_id' => 'y'])->assertStatus(422);
        $this->send($this->blank(), ['text' => '   ', 'attachment_ids' => [], 'client_id' => 'y'])->assertStatus(422);
    }

    public function test_failed_first_turn_can_be_retried_in_words(): void
    {
        $id = $this->blank();
        // 队列是空的：第一次理解需求失败
        $this->send($id, ['text' => '做一套采购管理系统', 'client_id' => 'a'])->assertStatus(202)->assertJsonPath('data.turn.status', 'failed');
        $this->deepseek->pushJson($this->clarifyPayload());
        $this->send($id, ['text' => '重试', 'client_id' => 'b'])->assertStatus(202)
            ->assertJsonPath('data.turn.kind', 'clarify')->assertJsonPath('data.turn.status', 'done')
            ->assertJsonPath('data.session.intent_text', '做一套采购管理系统');
    }

    public function test_clarify_endpoint_refuses_a_blank_session(): void
    {
        $this->postJson('/api/v1/ai/sessions/'.$this->blank().'/clarify', [], $this->headers())->assertStatus(422);
        $this->assertCount(0, $this->deepseek->calls);
    }

    // ---------- 幂等、并发、扣费 ----------

    public function test_same_client_id_returns_the_same_turn_and_runs_once(): void
    {
        Queue::fake();
        $id = $this->blank();
        $first = $this->send($id, ['text' => '做采购系统', 'client_id' => 'dup'])->assertStatus(202)->assertJsonPath('data.started', true)->json('data');
        $again = $this->send($id, ['text' => '做采购系统', 'client_id' => 'dup'])->assertStatus(202)->assertJsonPath('data.started', false)->json('data');

        $this->assertSame($first['turn']['id'], $again['turn']['id']);
        $this->assertSame($first['message']['id'], $again['message']['id']);
        Queue::assertPushed(RunClarifyJob::class, 1);
        $this->assertSame(1, AiGenMessage::query()->where('session_id', $id)->where('role', 'user')->count());

        // 另一个页签同时发了另一句：409，不落消息、不绑附件
        $a = $this->paste($id);
        $this->send($id, ['text' => '再加个合同', 'client_id' => 'other', 'attachment_ids' => [$a]])
            ->assertStatus(409)->assertJsonPath('code', 'TURN_RUNNING');
        $this->assertNull(AiSessionAttachment::query()->find($a)->message_id);
        $this->assertSame(1, AiGenMessage::query()->where('session_id', $id)->where('role', 'user')->count());
        Queue::assertPushed(RunClarifyJob::class, 1);
    }

    public function test_replay_of_an_older_message_points_at_its_own_turn(): void
    {
        $session = $this->outlined();
        foreach (['m1' => '供应商档案有什么用？', 'm2' => '那基础数据呢？'] as $cid => $text) {
            $this->deepseek->pushJson(['thinking' => '', 'intent' => 'question', 'confidence' => 0.95, 'reason' => '', 'reply' => ''])->pushJson(['reply' => '用来登记。']);
            $turns[$cid] = $this->send($session->id, ['text' => $text, 'client_id' => $cid])->assertStatus(202)->json('data.turn.id');
        }
        $calls = count($this->deepseek->calls);
        $this->send($session->id, ['text' => '供应商档案有什么用？', 'client_id' => 'm1'])->assertStatus(202)
            ->assertJsonPath('data.started', false)->assertJsonPath('data.turn.id', $turns['m1'])->assertJsonPath('data.turn.status', 'done');
        $this->assertCount($calls, $this->deepseek->calls);
    }

    public function test_replay_and_conflict_do_not_hold_or_release_someone_elses_quota(): void
    {
        config(['deepseek.quota.enforce' => true, 'atomic.company_url' => 'http://company.stub', 'deepseek.quota.rate.per_user_per_minute' => 4]);
        Http::fake(['http://company.stub/*' => Http::response(['plan_id' => 10, 'limits' => ['ai_traffic_quota' => 1000], 'unlimited' => false])]);
        PlanLimitClient::forget(7);
        Queue::fake();

        $held = static fn (): float => app(QuotaReservations::class)->total(7);
        $id = $this->blank();
        $this->assertSame(0.0, $held(), '建空白会话不预占额度');

        $this->send($id, ['text' => '做采购系统', 'client_id' => 'q1'])->assertStatus(202);
        $one = $held();
        $this->assertGreaterThan(0.0, $one);

        for ($i = 0; $i < 6; $i++) {
            $this->send($id, ['text' => '做采购系统', 'client_id' => 'q1'])->assertStatus(202)->assertJsonPath('data.started', false);
        }
        $this->assertSame($one, $held(), '重复提交不多占，也不把原来那笔放掉，也不占频率');

        $this->send($id, ['text' => '另一句', 'client_id' => 'q2'])->assertStatus(409);
        $this->assertSame($one, $held());
    }

    public function test_no_quota_blocks_the_first_message_but_not_the_blank_session(): void
    {
        config(['deepseek.quota.enforce' => true, 'atomic.company_url' => 'http://company.stub']);
        Http::fake(['http://company.stub/*' => Http::response(['plan_id' => 10, 'limits' => ['ai_traffic_quota' => 0], 'unlimited' => false])]);
        PlanLimitClient::forget(7);

        $id = $this->blank();
        $this->assertGreaterThan(0, $id);
        $this->send($id, ['text' => '做采购系统', 'client_id' => 'q1'])->assertStatus(403)->assertJsonPath('code', 'AI_NOT_IN_PLAN');
        $this->assertTrue(AiGenSession::query()->find($id)->isBlank());
        $this->assertSame(0, AiGenMessage::query()->where('session_id', $id)->count());
    }

    public function test_dispatch_failure_gives_the_message_back(): void
    {
        $id = $this->blank();
        $a = $this->paste($id);
        Queue::shouldReceive('connection')->andThrow(new \RuntimeException('queue down'));
        $this->send($id, ['text' => '做采购系统', 'client_id' => 'z', 'attachment_ids' => [$a]])->assertStatus(500);

        $session = AiGenSession::query()->find($id);
        $this->assertTrue($session->isBlank());
        $this->assertFalse(TurnStream::isRunning($session));
        $this->assertNull(AiSessionAttachment::query()->find($a)->message_id);
        $this->assertSame(0, AiGenMessage::query()->where('session_id', $id)->where('role', 'user')->count());
    }

    public function test_bad_client_id_and_wizard_are_refused(): void
    {
        $id = $this->blank();
        $this->send($id, ['text' => '做', 'client_id' => "a' or 1=1"])->assertStatus(422);
        $this->send($id, ['text' => '做', 'client_id' => str_repeat('a', 65)])->assertStatus(422);
        $this->send($id, ['text' => str_repeat('长', 20001), 'client_id' => 'a'])->assertStatus(422);
        $this->send($id, ['text' => '做', 'model' => 'https://evil/', 'client_id' => 'a'])->assertStatus(422);
        $this->send($id, ['text' => '做系统', 'client_id' => 'a'], 8)->assertStatus(404);

        $wizard = app(SessionService::class)->create(7, 42, '做一个采购系统');
        $this->send($wizard->id, ['text' => '改一下', 'client_id' => 'a'])->assertStatus(422);
    }

    // ---------- 附件 ----------

    public function test_attachments_of_other_sessions_or_companies_cannot_be_bound(): void
    {
        Queue::fake();
        $mine = $this->blank();
        $own = $this->paste($mine);
        $otherSession = $this->blank();
        $sibling = $this->paste($otherSession);
        $foreign = $this->paste($this->blank(8), 'secret', 8);

        foreach ([$sibling, $foreign, 999999] as $bad) {
            $this->send($mine, ['text' => '做系统', 'attachment_ids' => [$own, $bad], 'client_id' => 'b'.$bad])
                ->assertStatus(422)->assertJsonPath('code', 'ATTACHMENT_NOT_AVAILABLE');
        }
        $this->assertSame(0, AiSessionAttachment::query()->whereNotNull('message_id')->count());
        $this->assertTrue(AiGenSession::query()->find($mine)->isBlank(), '没发成，会话仍是空白');

        $this->send($mine, ['text' => '做系统', 'attachment_ids' => [$own, $own], 'client_id' => 'x'])->assertStatus(422);
        $this->send($mine, ['text' => '做系统', 'attachment_ids' => range(1, 11), 'client_id' => 'x'])->assertStatus(422);
        $this->send($mine, ['text' => '做系统', 'attachment_ids' => [$own], 'client_id' => 'ok'])->assertStatus(202);

        // 发出去的附件在这一回合跑完之前不能删，原文接口只认粘贴且跨企业看不到
        $this->deleteJson("/api/v1/ai/sessions/{$mine}/attachments/{$own}", [], $this->headers())->assertStatus(409)->assertJsonPath('code', 'TURN_RUNNING');
        $this->getJson("/api/v1/ai/sessions/{$mine}/attachments/{$own}/text", $this->headers())->assertOk()->assertJsonPath('data.text', "编号\n名称");
        $this->getJson("/api/v1/ai/sessions/{$mine}/attachments/{$own}/text", $this->headers(8))->assertStatus(404);
        $this->getJson("/api/v1/ai/sessions/{$mine}/attachments/{$sibling}/text", $this->headers())->assertStatus(404);
    }

    public function test_job_waits_for_recognition_then_goes_on_and_names_the_unfinished_file(): void
    {
        $session = $this->outlined();
        $make = static fn (string $name, string $status): AiSessionAttachment => AiSessionAttachment::query()->create([
            'company_id' => 7, 'session_id' => $session->id, 'user_id' => 42, 'kind' => 'document', 'filename' => $name, 'ext' => 'txt', 'size_bytes' => 1,
            'storage_path' => 'x/'.$name, 'status' => $status, 'digest_json' => [],
        ]);
        $slow = $make('部门.xlsx', 'pending');
        $stuck = $make('大文件.pdf', 'processing');

        // 等到第 3 秒时其中一份读完，另一份一直没好
        Sleep::whenFakingSleep(function () use ($slow): void {
            static $n = 0;
            if (++$n === 3) {
                $slow->update(['status' => 'done']);
            }
        });
        $this->deepseek->pushJson(['thinking' => '', 'intent' => 'question', 'confidence' => 0.95, 'reason' => '', 'reply' => ''])->pushJson(['reply' => '看到了。']);

        $turn = $this->send($session->id, ['text' => '这个表是干嘛的？', 'attachment_ids' => [$slow->id, $stuck->id], 'client_id' => 'w'])
            ->assertStatus(202)->assertJsonPath('data.turn.status', 'done')->json('data.turn.id');
        Sleep::assertSleptTimes(90);

        $texts = AiGenTurnEvent::query()->where('turn_id', $turn)->where('event', 'status')->orderBy('seq')->get()->map(static fn ($e) => $e->payload_json['text'])->all();
        $this->assertContains('正在读取附件…', $texts);
        $said = implode('|', $texts);
        $this->assertStringContainsString('「大文件.pdf」还没读完', $said);
        $this->assertStringNotContainsString('「部门.xlsx」还没读完', $said);
    }

    // ---------- 待确认操作卡 ----------

    public function test_action_result_emits_an_action_card_and_finishes(): void
    {
        $chat = Mockery::mock(ChatService::class);
        $chat->shouldReceive('chat')->once()->andReturn([
            'kind' => 'action', 'action_id' => 88, 'reply' => '好的，要建 3 条规则，请确认。', 'ops' => [], 'notes' => [],
            'needs_clarification' => false, 'resume_stage' => null, 'blueprint_id' => null, 'version' => null,
        ]);
        $this->app->instance(ChatService::class, $chat);

        $session = $this->outlined();
        $turn = $this->send($session->id, ['text' => '帮我加三条规则', 'client_id' => 'act'])->assertStatus(202)->assertJsonPath('data.turn.status', 'done')->json('data.turn.id');

        $events = AiGenTurnEvent::query()->where('turn_id', $turn)->orderBy('seq')->get();
        $card = $events->firstWhere('event', 'card')->payload_json;
        $this->assertSame(['kind' => 'action', 'action_id' => 88], $card);
        $this->assertSame('action', $events->last()->payload_json['kind']);
        $this->assertSame(88, $events->last()->payload_json['action_id']);
    }

    // ---------- 对话里请新专家 ----------

    /** 对话本身用替身，模型调用次数就只剩「请专家」那一次 */
    private function fakeChat(int $times): void
    {
        $chat = Mockery::mock(ChatService::class);
        $chat->shouldReceive('chat')->times($times)->andReturn([
            'kind' => 'question', 'reply' => '好的', 'ops' => [], 'notes' => [],
            'needs_clarification' => false, 'resume_stage' => null, 'blueprint_id' => null, 'version' => null,
        ]);
        $this->app->instance(ChatService::class, $chat);
    }

    /** 目录已确认、桌上还摆着一份待定方案 */
    private function withProposal(): AiGenSession
    {
        $session = $this->outlined();
        AiGenProposal::query()->create([
            'session_id' => $session->id, 'version' => 1, 'status' => AiGenProposal::STATUS_PENDING, 'instruction' => '完善采购',
            'analysis_json' => ['analysis' => '先这样'], 'plan_json' => [], 'ops_json' => [], 'questions_json' => [], 'created_by' => 42,
        ]);

        return $session;
    }

    private function safetyExpert(): AiExpert
    {
        $expert = AiExpert::query()->create([
            'company_id' => null, 'code' => 'safety_production', 'name' => '安全生产专家', 'persona' => '',
            'routing_hints_json' => ['keywords' => ['隐患排查']], 'status' => 'active',
        ]);
        $expert->packs()->create(['version' => 1, 'is_current' => true, 'pack_json' => ['modules' => [
            ['key' => 'hazard', 'name' => '隐患排查', 'priority' => 'core', 'purpose' => '隐患', 'forms' => [
                ['key' => 'frm_hazard', 'name' => '隐患记录', 'node_type' => 'form', 'fields' => []],
            ]],
        ]]]);

        return $expert;
    }

    public function test_a_new_domain_said_over_a_pending_proposal_invites_the_expert_first(): void
    {
        $expert = $this->safetyExpert();
        foreach (['再把隐患排查也加进来', '能不能把隐患排查也加进来？', '加隐患排查'] as $i => $text) {
            $this->fakeChat(1);
            $session = $this->withProposal();
            $this->deepseek->pushJson(['members' => [['expert_code' => 'safety_production', 'confidence' => 0.9, 'scope' => '安全生产', 'reason' => '要求加入']]]);

            $turn = $this->send($session->id, ['text' => $text, 'client_id' => 'ex'.$i])->assertStatus(202)->assertJsonPath('data.turn.status', 'done')->json('data.turn.id');

            $this->assertSame([$expert->id], array_column(ExpertTeam::members($session->refresh()), 'expert_id'), $text);
            $this->assertCount($i + 1, $this->deepseek->calls);
            $this->assertTrue(AiGenMessage::query()->where('turn_id', $turn)->where('content', 'like', '%安全生产专家%')->exists());
        }
    }

    public function test_other_kinds_of_talk_never_spend_a_call_on_inviting_experts(): void
    {
        $this->safetyExpert();
        $texts = ['加一条规则：隐患排查都要拍照', '记住隐患排查每周一次', '生成隐患排查的演示数据', '隐患排查是什么意思？', '把供应商电话改成必填'];
        $this->fakeChat(count($texts));
        $session = $this->withProposal();

        foreach ($texts as $i => $text) {
            $this->send($session->id, ['text' => $text, 'client_id' => 'no'.$i])->assertStatus(202)->assertJsonPath('data.turn.status', 'done');
            $this->assertCount(0, $this->deepseek->calls, $text);
        }
        $this->assertSame([], ExpertTeam::members($session->refresh()));
    }

    public function test_failing_to_invite_an_expert_does_not_fail_the_turn(): void
    {
        $this->fakeChat(1);
        $experts = Mockery::mock(SessionExpert::class);
        $experts->shouldReceive('expandFor')->once()->andThrow(new \RuntimeException('坏了'));
        $this->app->instance(SessionExpert::class, $experts);

        $this->send($this->withProposal()->id, ['text' => '再把隐患排查也加进来', 'client_id' => 'bad'])->assertStatus(202)->assertJsonPath('data.turn.status', 'done');
    }

    /** 没有待定方案时由 ChatService 按真实意图请：整条链路只请一次，提问时不请 */
    public function test_without_a_proposal_the_expert_is_invited_exactly_once(): void
    {
        $asked = [];
        $experts = Mockery::mock(SessionExpert::class);
        $experts->shouldReceive('expandFor')->andReturnUsing(static function ($session, string $text) use (&$asked): array {
            $asked[] = $text;

            return [];
        });
        $this->app->instance(SessionExpert::class, $experts);
        $session = $this->outlined();

        $this->deepseek->pushJson(['intent' => 'question', 'confidence' => 0.9]);
        $this->deepseek->pushJson(['reply' => '就是找隐患。']);
        $this->send($session->id, ['text' => '隐患排查是什么意思？', 'client_id' => 'q'])->assertStatus(202);
        $this->assertSame([], $asked);

        $this->deepseek->pushJson(['intent' => 'quick_edit', 'confidence' => 0.95]);
        $this->deepseek->pushJson(['reply' => '要一起改菜单名吗？', 'needs_clarification' => true, 'ops' => []]);
        $this->send($session->id, ['text' => '供应商档案改名叫供应商名录', 'client_id' => 'e'])->assertStatus(202)->assertJsonPath('data.turn.status', 'done');
        $this->assertSame(['供应商档案改名叫供应商名录'], $asked);
    }

    public function test_old_callers_without_client_id_keep_working(): void
    {
        Queue::fake();
        $session = $this->outlined();
        $this->postJson("/api/v1/ai/sessions/{$session->id}/chat", ['text' => '加个字段'], $this->headers())->assertStatus(202)->assertJsonPath('data.started', true);
        $this->postJson("/api/v1/ai/sessions/{$session->id}/chat", ['text' => '再加一个'], $this->headers())->assertStatus(202)->assertJsonPath('data.started', false);
        Queue::assertPushed(RunChatJob::class, 1);
        $this->assertNull($session->refresh()->prefs_json);
    }

    public function test_agents_are_kept_for_replay_and_status_message_is_marked_done(): void
    {
        $session = $this->outlined();
        $turn = TurnStream::begin($session, 'pipeline', ['label' => 'x']);
        $turn->status('fields', '正在生成字段');
        $turn->agent(5, '采购专家', 'lead', '供应商档案');
        $turn->agent(null, '通用', 'member', '合同');
        $turn->thinking('想一想');
        $turn->finish();

        $status = AiGenMessage::query()->where('turn_id', $turn->id)->where('kind', 'status')->first();
        $this->assertSame(['采购专家', '通用'], array_column($status->payload_json['agents'], 'name'));
        $this->assertSame(['done', 'done'], array_column($status->payload_json['agents'], 'state'));
        $this->assertGreaterThanOrEqual(1, AiGenMessage::query()->where('turn_id', $turn->id)->where('kind', 'thinking')->first()->payload_json['seconds']);
    }

    public function test_publishing_uses_the_name_the_user_chose_after_the_outline(): void
    {
        Http::fake(['*' => Http::response(['data' => []])]);
        foreach ([true, false] as $renamed) {
            $session = $this->outlined();
            if ($renamed) {
                app(SessionService::class)->rename($session, '老王采购');
            }
            $importer = Mockery::mock(BlueprintImporter::class);
            $importer->shouldReceive('import')->once()
                ->withArgs(static fn ($w, array $blueprint): bool => $blueprint['app'] === ['name' => $renamed ? '老王采购' : '采购管理', 'icon' => 'x'])
                ->andReturn(new ImportOutcome('succeeded', [], []));
            (new ImportBlueprintJob($session->id, 7, 42, 'publish', ['run' => ['id' => 1], 'blueprint' => ['app' => ['name' => '采购管理', 'icon' => 'x']]]))
                ->handle($importer, Mockery::mock(BlueprintSyncer::class));
        }
    }
}
