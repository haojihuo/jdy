<?php

namespace Tests\Feature;

use App\Domain\Attachments\AiSessionAttachment;
use App\Domain\Attachments\AttachmentScope;
use App\Domain\Context\SessionContext;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Prompt\PromptAugment;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnStream;
use App\Domain\Requirements\AttachmentTables;
use App\Domain\Requirements\RequirementService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 附件按消息生效（2026-12-17 用户改契约）。不调真实模型：看的是拼进提示词的附件内容（SessionContext / PromptAugment /
 * AttachmentTables / RequirementService），回合用 Queue::fake 停在「已开始」，要收尾时手动 finish。
 *
 * 用户原话：「我只发了你本地对话的附件，结果其他对话，仍然可以读取」「不是，我说的是对话是每一条消息」。
 */
class AttachmentScopeTest extends TestCase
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

    private function headers(int $company = 7, int $user = 42): array
    {
        return ['X-Company-Id' => (string) $company, 'X-User-Id' => (string) $user];
    }

    private function send(int $session, array $body, int $company = 7, int $user = 42)
    {
        return $this->postJson("/api/v1/ai/sessions/{$session}/chat?async=1", $body + ['client_id' => uniqid('c', true)], $this->headers($company, $user));
    }

    /** 粘贴转成的附件：本地就「识别完成」，正文能解析成表格 */
    private function paste(int $session, string $name, string $text, int $company = 7, int $user = 42): int
    {
        return (int) $this->postJson("/api/v1/ai/sessions/{$session}/attachments", [
            'filename' => $name, 'content_base64' => base64_encode($text), 'origin' => 'paste',
        ], $this->headers($company, $user))->assertStatus(201)->json('data.id');
    }

    private function finishTurn(int $sessionId): void
    {
        $s = AiGenSession::query()->find($sessionId);
        TurnStream::resume($s)?->finish(['result' => 'test']);
    }

    /** 拼进各阶段提示词的参考数据（附件摘要那一块） */
    private function promptData(int $sessionId): string
    {
        $s = AiGenSession::query()->find($sessionId);

        return app(SessionContext::class)->promptBlock($sessionId)."\n".PromptAugment::data($s, 'fields');
    }

    /** @return list<int> 修改时拼进提示词的附件表格（RequirementService::forTurn → catalog） */
    private function turnTables(int $sessionId, string $instruction): array
    {
        $s = AiGenSession::query()->find($sessionId);
        $set = app(RequirementService::class)->forTurn($s, Blueprint::fromArray(['columns' => []]), $instruction, []);

        return array_map(static fn (array $t): int => (int) $t['attachment_id'], $set['tables']);
    }

    private function generated(int $company = 7, int $user = 42): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create($company, $user, '做一套采购管理系统', SessionMode::Studio);
        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'purchase', 'app' => ['name' => '采购管理'],
            'modules' => [['key' => 'supplier', 'name' => '供应商', 'selected' => true]],
        ]), $user);
        $sessions->confirmStage($session, $user);
        $sessions->beginGeneration($session, Stage::Outline);
        $sessions->completeGeneration($session, Stage::Outline, Blueprint::fromArray([
            'app' => ['name' => '采购管理'],
            'columns' => [
                ['key' => 'grp_base', 'name' => '基础数据', 'node_type' => 'group', 'order' => 1],
                ['key' => 'frm_supplier', 'name' => '供应商档案', 'node_type' => 'form', 'parent_key' => 'grp_base', 'order' => 2, 'module' => 'supplier'],
            ],
        ]), $user);
        $sessions->confirmStage($session, $user);
        // 生成完了，等发布
        $session->forceFill(['stage' => Stage::Import->value, 'phase' => 'ready'])->save();

        return $session->refresh();
    }

    public function test_generation_event_keeps_attachment_then_later_messages_do_not(): void
    {
        Queue::fake();
        $id = (int) $this->postJson('/api/v1/ai/sessions', ['blank' => true], $this->headers())->json('data.id');
        $a = $this->paste($id, '部门清单.txt', "部门\n销售部\n财务部\n生产部");

        // 消息 1 带附件：开启一次生成
        $this->send($id, ['text' => '做一套请假系统', 'attachment_ids' => [$a]])->assertStatus(202);
        $this->assertStringContainsString('部门清单', $this->promptData($id));
        $this->assertSame([$a], $this->turnTables($id, '做一套请假系统'));
        $this->assertSame(AttachmentScope::MODE_GENERATION, AiGenSession::query()->find($id)->attach_scope_json['mode']);
        $this->finishTurn($id);

        // 消息 2：回答反问（还在理解需求阶段，没提附件）——还在这次生成里，照样带
        $this->send($id, ['text' => '要审批，部门经理审'])->assertStatus(202);
        $this->assertStringContainsString('部门清单', $this->promptData($id));
        $this->finishTurn($id);

        // 规划、生成（不是新消息）：仍然带
        $s = AiGenSession::query()->find($id);
        $s->forceFill(['stage' => Stage::Fields->value, 'phase' => 'generating'])->save();
        $this->assertStringContainsString('部门清单', $this->promptData($id));

        // 生成结束
        $s->forceFill(['stage' => Stage::Import->value, 'phase' => 'ready'])->save();

        // 消息 3：没提附件 → 不带
        $this->send($id, ['text' => '把请假单的标题改成请假申请'])->assertStatus(202);
        $this->assertStringNotContainsString('部门清单', $this->promptData($id));
        $this->assertSame([], $this->turnTables($id, '把请假单的标题改成请假申请'));
        $this->finishTurn($id);
    }

    public function test_reference_reads_only_the_named_one_and_only_for_that_message(): void
    {
        Queue::fake();
        $s = $this->generated();
        $dept = $this->paste($s->id, '部门清单.txt', "部门\n销售部\n财务部");
        $kind = $this->paste($s->id, '请假类型.txt', "类型\n年假\n病假\n事假");

        // 消息 1 带两份附件：这一回合两份都能用（契约 30 用例「做个下拉，选项用附件里的」）
        $this->send($s->id, ['text' => '做个下拉，选项用附件里的', 'attachment_ids' => [$dept, $kind]])->assertStatus(202);
        $this->assertEqualsCanonicalizing([$dept, $kind], $this->turnTables($s->id, '做个下拉，选项用附件里的'));
        $this->finishTurn($s->id);

        // 消息 3：没提 → 不带
        $this->send($s->id, ['text' => '把标题改成请假申请'])->assertStatus(202);
        $this->assertSame([], $this->turnTables($s->id, '把标题改成请假申请'));
        $this->assertStringNotContainsString('部门清单', $this->promptData($s->id));
        $this->finishTurn($s->id);

        // 消息 4：「按刚才那个请假类型的表」→ 只带点名的那一份
        $this->send($s->id, ['text' => '请假类型字段按刚才那个请假类型的表做成下拉'])->assertStatus(202);
        $this->assertSame([$kind], $this->turnTables($s->id, '请假类型字段按刚才那个请假类型的表做成下拉'));
        $this->assertStringNotContainsString('部门清单', $this->promptData($s->id));
        $this->finishTurn($s->id);

        // 「再次引用」放进输入框的是「参考附件「部门清单.txt」，」：下一条带上
        $this->send($s->id, ['text' => '参考附件「部门清单.txt」，把部门做成下拉'])->assertStatus(202);
        $this->assertSame([$dept], $this->turnTables($s->id, '参考附件「部门清单.txt」，把部门做成下拉'));
        $this->assertStringContainsString('部门清单', $this->promptData($s->id));
        $this->finishTurn($s->id);

        // 再下一条：不带
        $this->send($s->id, ['text' => '加一个备注字段'])->assertStatus(202);
        $this->assertSame([], $this->turnTables($s->id, '加一个备注字段'));
        $this->assertStringNotContainsString('部门清单', $this->promptData($s->id));
    }

    public function test_unclear_reference_asks_which_file_without_calling_the_model(): void
    {
        $s = $this->generated();
        $dept = $this->paste($s->id, '部门清单.txt', "部门\n销售部");
        $kind = $this->paste($s->id, '请假类型.txt', "类型\n年假");
        // 两份随同一条消息发过、那件事已经办完
        $m = AiGenMessage::query()->create(['session_id' => $s->id, 'stage' => 'import', 'role' => 'user', 'is_conversation' => true, 'content' => '看看这两份']);
        AiSessionAttachment::query()->whereIn('id', [$dept, $kind])->update(['message_id' => $m->id]);
        $s->forceFill(['attach_scope_json' => ['ids' => [], 'mode' => 'none', 'message_id' => $m->id, 'via' => 'message']])->save();

        $this->send($s->id, ['text' => '按刚才那个表做个下拉'])->assertStatus(202)->assertJsonPath('data.turn.status', 'done');

        $this->assertSame(0, count($this->deepseek->calls), '指代不清只问一句，不调模型');
        $reply = (string) AiGenMessage::query()->where('session_id', $s->id)->where('role', 'system')->latest('id')->value('content');
        $this->assertStringContainsString('部门清单.txt', $reply);
        $this->assertStringContainsString('请假类型.txt', $reply);
        $this->assertSame([], AiGenSession::query()->find($s->id)->attach_scope_json['ids']);
    }

    public function test_modify_keeps_attachment_while_its_proposal_is_open(): void
    {
        Queue::fake();
        $s = $this->generated();
        $a = $this->paste($s->id, '物料.txt', "物料\n螺丝\n螺母");
        $this->send($s->id, ['text' => '按这个表加一张物料档案', 'attachment_ids' => [$a]])->assertStatus(202);
        $this->finishTurn($s->id);
        // 这一回合出了方案，用户接着提意见：这次修改还没完
        AiGenProposal::query()->create([
            'session_id' => $s->id, 'version' => 1, 'status' => AiGenProposal::STATUS_PENDING, 'instruction' => '按这个表加一张物料档案',
            'analysis_json' => [], 'plan_json' => [], 'ops_json' => [], 'questions_json' => [], 'created_by' => 42,
        ]);
        $this->send($s->id, ['text' => '再加个规格型号'])->assertStatus(202);
        $this->assertSame([$a], $this->turnTables($s->id, '再加个规格型号'));
        $this->finishTurn($s->id);

        // 方案定了：下一条新消息不再带
        AiGenProposal::query()->where('session_id', $s->id)->update(['status' => AiGenProposal::STATUS_ACCEPTED]);
        $this->send($s->id, ['text' => '把标题改一下'])->assertStatus(202);
        $this->assertSame([], $this->turnTables($s->id, '把标题改一下'));
    }

    public function test_isolation_other_session_user_and_company_cannot_use_the_attachment(): void
    {
        Queue::fake();
        $a1 = (int) $this->postJson('/api/v1/ai/sessions', ['blank' => true], $this->headers())->json('data.id');
        $att = $this->paste($a1, '机密名单.txt', "姓名\n张三");
        $this->send($a1, ['text' => '做个花名册', 'attachment_ids' => [$att]])->assertStatus(202);

        // 同一用户的会话 B、同企业另一用户的会话、别的企业的会话
        $this->finishTurn($a1);
        $b = (int) $this->postJson('/api/v1/ai/sessions', ['blank' => true], $this->headers())->json('data.id');
        $this->send($b, ['text' => '参考附件「机密名单.txt」做系统'])->assertStatus(202);
        $c = (int) $this->postJson('/api/v1/ai/sessions', ['blank' => true], $this->headers(7, 43))->json('data.id');
        $this->send($c, ['text' => '按刚才那个附件做'], 7, 43)->assertStatus(202);
        $d = (int) $this->postJson('/api/v1/ai/sessions', ['blank' => true], $this->headers(8, 50))->json('data.id');
        $this->send($d, ['text' => '按机密名单做'], 8, 50)->assertStatus(202);

        foreach ([$b, $c, $d] as $other) {
            $this->assertStringNotContainsString('机密名单', $this->promptData($other));
            $this->assertSame([], app(AttachmentTables::class)->forSession(AiGenSession::query()->find($other)));
        }
        // 会话 A 自己正常
        $this->assertStringContainsString('机密名单', $this->promptData($a1));

        // 直接调接口拿别人的附件 id：404 / 422
        $this->getJson("/api/v1/ai/sessions/{$b}/attachments/{$att}/text", $this->headers())->assertStatus(404);
        $this->getJson("/api/v1/ai/sessions/{$a1}/attachments/{$att}/text", $this->headers(8, 50))->assertStatus(404);
        $this->deleteJson("/api/v1/ai/sessions/{$d}/attachments/{$att}", [], $this->headers(8, 50))->assertStatus(404);
        $this->postJson("/api/v1/ai/sessions/{$b}/attachments/{$att}/retry", [], $this->headers())->assertStatus(404);
        $this->getJson("/api/v1/ai/sessions/{$a1}/context", $this->headers(8, 50))->assertStatus(404);
        $this->finishTurn($b);
        $this->send($b, ['text' => '用这个', 'attachment_ids' => [$att]])->assertStatus(422)->assertJsonPath('code', 'ATTACHMENT_NOT_AVAILABLE');
    }
}
