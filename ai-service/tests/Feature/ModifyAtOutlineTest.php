<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 目录还没确认时下达修改指令。
 *
 * 这是工作台里最早能用上自然语言的时刻 —— 目录刚出来，用户一眼看出少了一张
 * 表单，直接在对话里说了。此时字段一个都还没生成，所以这一轮改完之后唯一
 * 合理的去处是「回到目录待确认」，而不是往流水线下游跑。
 */
class ModifyAtOutlineTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    /** 造一个「需求已确认、目录已生成但还没确认」的会话 */
    private function sessionAwaitingOutline(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '做一套采购管理系统', SessionMode::Studio);

        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'purchase',
            'app' => ['name' => '采购管理'],
            'modules' => [['key' => 'supplier', 'name' => '供应商']],
        ]), 42);
        $sessions->confirmStage($session, 42);

        $sessions->beginGeneration($session, Stage::Outline);
        $sessions->completeGeneration($session, Stage::Outline, Blueprint::fromArray([
            'app' => ['name' => '采购管理'],
            'columns' => [
                ['key' => 'grp_base', 'name' => '基础数据', 'node_type' => 'group', 'order' => 1],
                ['key' => 'frm_supplier', 'name' => '供应商档案', 'node_type' => 'form', 'parent_key' => 'grp_base', 'order' => 2],
            ],
        ]), 42);

        $session = $session->refresh();

        // 前置条件：确认目录那道门还开着
        $this->assertSame(Stage::Outline, $session->stage);
        $this->assertSame(SessionPhase::Clarified, $session->phaseOrDerived());

        return $session;
    }

    public function test_modifying_the_outline_leaves_the_session_awaiting_confirmation(): void
    {
        $session = $this->sessionAwaitingOutline();

        $this->deepseek->pushJson([
            'reply' => '加上了采购申请。',
            'needs_clarification' => false,
            'ops' => [
                [
                    'op' => 'add_form',
                    'key' => 'frm_request',
                    'name' => '采购申请',
                    'nodeType' => 'flow_form',
                    'parentKey' => 'grp_base',
                    'purpose' => '记录采购需求',
                ],
            ],
        ]);

        $result = app(ModifyService::class)->modify($session, '再加一张采购申请表单', [], 42);

        $session = $session->refresh();

        // 改动本身生效了
        $this->assertFalse($result['needs_clarification']);
        $this->assertNotNull($result['record']);

        // 但阶段指针没有越过「确认目录」那道门，相位也没有掉进生成中
        $this->assertNull($result['resume_stage']);
        $this->assertSame(Stage::Outline, $session->stage);
        $this->assertSame(SessionPhase::Clarified, $session->phaseOrDerived());

        // 还能接着改：卡在 generating 的会话是连指令都下不了的
        $this->assertTrue($session->phaseOrDerived()->acceptsModify());
    }

    /**
     * 兜底：流水线在任何一格抛错，都不能把会话留在「生成中」。
     *
     * 这一条比上面两条更重要 —— 上面修的是一个具体的错，这一条保证的是
     * 「下一个还没想到的错」不会再让用户彻底卡死。
     */
    public function test_a_pipeline_failure_leaves_the_session_open_to_instructions(): void
    {
        $sessions = app(SessionService::class);
        $session = $this->sessionAwaitingOutline();

        // 手工把会话推成「目录已确认、正在生成」，但字段那一格是空的，
        // 于是 relations 必然撞上「上游未确认」
        $sessions->confirmStage($session, 42);
        $session->refresh()->update([
            'stage' => Stage::Relations->value,
            'phase' => SessionPhase::Generating->value,
        ]);
        $session->refresh();

        try {
            app(PipelineService::class)->advance($session->refresh(), 42);
            $this->fail('上游没确认时 relations 应当拒绝');
        } catch (StageConflictException $e) {
            $this->assertSame(422, $e->status);
        }

        $session = $session->refresh();

        $this->assertSame(SessionPhase::NeedsFix, $session->phaseOrDerived());
        $this->assertTrue($session->phaseOrDerived()->acceptsModify());
        $this->assertNotNull($session->last_error);
    }

    /**
     * 已经卡住的会话要能自己回到目录确认那一步。
     *
     * 修好 ModifyService 之后不会再有新的会话掉进来，但已经掉进去的那些
     * 还在库里 —— 用户刷新一次页面，前端会照着 generating 相位再推一次
     * 流水线，这一推就得把它捞回来。
     */
    public function test_a_session_stranded_before_the_outline_gate_heals_itself(): void
    {
        $session = $this->sessionAwaitingOutline();

        // 复现旧代码留下的现场：阶段指针被拨到了 relations，相位是生成中，
        // 但目录从来没被确认过
        $session->update([
            'stage' => Stage::Relations->value,
            'phase' => SessionPhase::Generating->value,
        ]);

        try {
            app(PipelineService::class)->advance($session->refresh(), 42);
            $this->fail('目录没确认时 relations 应当拒绝');
        } catch (StageConflictException) {
            // 预期之内
        }

        $session = $session->refresh();

        $this->assertSame(Stage::Outline, $session->stage);
        $this->assertSame(SessionPhase::Clarified, $session->phaseOrDerived());
        $this->assertNull($session->last_error);

        // 确认目录时拿到的必须是改过的那一版，不是改动之前的
        $confirmable = app(BlueprintRepository::class)->latestRecord($session, Stage::Outline);
        $this->assertSame(app(BlueprintRepository::class)->latestRecord($session)?->id, $confirmable?->id);
    }

    /**
     * 目录一确认、流水线一排进队列，会话就得读成「生成中」。
     *
     * 以前相位要等字段那一格跑完才从 outlined 切到 generating，而字段恰恰是最慢的
     * 一段。这几分钟里刷新页面，前端只看相位会以为什么都没在跑，正在生成的提示
     * 和进度就一起没了。读接口上 progress.alive 与 phase 必须同时说「在跑」。
     */
    public function test_queuing_the_pipeline_marks_the_session_generating_before_the_first_stage_finishes(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $sessions = app(SessionService::class);
        $session = $this->sessionAwaitingOutline();
        $sessions->confirmStage($session, 42);
        $session->refresh();

        $this->assertSame(SessionPhase::Outlined, $session->phaseOrDerived());
        $this->assertSame(Stage::Fields, $session->stage);

        $dispatched = app(PipelineService::class)->start($session, 42);
        $session->refresh();

        $this->assertTrue($dispatched);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RunPipelineJob::class, 1);

        $this->assertSame(SessionPhase::Generating, $session->phaseOrDerived());
        $this->assertTrue(\App\Domain\Generation\Pipeline\PipelineProgress::isAlive($session));
        $this->assertFalse($session->phaseOrDerived()->acceptsModify());

        // 再按一次开始（刷新页面）：不派第二条，相位也不变
        $this->assertFalse(app(PipelineService::class)->start($session->refresh(), 42));
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\RunPipelineJob::class, 1);
        $this->assertSame(SessionPhase::Generating, $session->refresh()->phaseOrDerived());
    }

    /**
     * 用户说的那句话必须留在对话里。
     *
     * 以前只记 AI 的回复，用户自己的话从来没落过库 —— 工作台的对话流里于是只有
     * 一半：他说完，他的字消失，只剩 AI 在自言自语。判据是 is_conversation 而不是
     * 字数，写长一点的需求也不会被当成提示词吞掉。
     */
    public function test_the_instruction_the_user_typed_stays_in_the_conversation(): void
    {
        $session = $this->sessionAwaitingOutline();

        $this->deepseek->pushJson([
            'reply' => '改好了。',
            'needs_clarification' => false,
            'ops' => [
                ['op' => 'rename_column', 'key' => 'frm_supplier', 'name' => '供应商台账'],
            ],
        ]);

        // 故意写长：旧的长度判据（400 字）会把这句话当成阶段提示词滤掉
        $said = '供应商档案改叫供应商台账，'.str_repeat('顺便说一下为什么：', 60);

        app(ModifyService::class)->modify($session, $said, ['kind' => 'column', 'ids' => ['frm_supplier']], 42);

        $conversation = $session->refresh()->messages()
            ->where('is_conversation', true)
            ->orderBy('id')
            ->get();

        $this->assertSame(['user', 'system'], $conversation->pluck('role')->all());
        $this->assertSame($said, $conversation[0]->content);
        $this->assertSame(['kind' => 'column', 'ids' => ['frm_supplier']], $conversation[0]->selection_json);
        // 回复照实列出改了什么（模型的那句话留在开头）
        $this->assertStringStartsWith('改好了。', $conversation[1]->content);
        $this->assertStringContainsString('「供应商档案」改名为「供应商台账」', $conversation[1]->content);

        // 发给模型的整段提示词还在库里备查，只是不算对话
        $this->assertTrue(
            $session->messages()->where('is_conversation', false)->where('role', 'user')->exists(),
        );
    }

    /** 改完的目录要能照常确认，并带着新栏目进入流水线 */
    public function test_the_modified_outline_can_still_be_confirmed(): void
    {
        $session = $this->sessionAwaitingOutline();

        $this->deepseek->pushJson([
            'reply' => '改好了。',
            'needs_clarification' => false,
            'ops' => [
                ['op' => 'rename_column', 'key' => 'frm_supplier', 'name' => '供应商台账'],
            ],
        ]);

        app(ModifyService::class)->modify($session, '供应商档案改叫供应商台账', [], 42);

        $session = app(SessionService::class)->confirmStage($session->refresh(), 42);

        $this->assertSame(Stage::Fields, $session->stage);
        $this->assertSame(SessionPhase::Outlined, $session->phaseOrDerived());

        $latest = app(BlueprintRepository::class)->latest($session);
        $this->assertSame('供应商台账', $latest->findColumn('frm_supplier')['name']);
    }
}
