<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 「先出方案再动手」这条路。
 *
 * 要守住的：方案里越界的 ops 会被驳回并回灌重出；方案不改蓝图；同意才落版本并走
 * 和直接修改同一条路；回答问题 / 口头改进会出新版本并把旧的标掉；对话入口在桌上有
 * 待定方案时把新话当作意见。
 */
class ProposalServiceTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $deepseek;

    protected function setUp(): void
    {
        parent::setUp();

        $this->deepseek = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->deepseek);
    }

    private function sessionAwaitingOutline(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $session = $sessions->create(7, 42, '做一套生产管理系统', SessionMode::Studio);

        $sessions->beginGeneration($session, Stage::Clarify);
        $sessions->completeGeneration($session, Stage::Clarify, Blueprint::fromArray([
            'domain' => 'manufacturing',
            'app' => ['name' => '生产管理'],
            'modules' => [['key' => 'production', 'name' => '生产']],
        ]), 42);
        $sessions->confirmStage($session, 42);

        $sessions->beginGeneration($session, Stage::Outline);
        $sessions->completeGeneration($session, Stage::Outline, Blueprint::fromArray([
            'app' => ['name' => '生产管理'],
            'columns' => [
                ['key' => 'grp_prod', 'name' => '生产', 'node_type' => 'group', 'order' => 1],
                ['key' => 'frm_wo', 'name' => '生产工单', 'node_type' => 'flow_form', 'parent_key' => 'grp_prod', 'order' => 2],
                ['key' => 'grp_sales', 'name' => '销售', 'node_type' => 'group', 'order' => 3],
                ['key' => 'frm_so', 'name' => '销售订单', 'node_type' => 'form', 'parent_key' => 'grp_sales', 'order' => 4],
            ],
        ]), 42);

        return $session->refresh();
    }

    private function goodProposal(array $overrides = []): array
    {
        return $overrides + [
            'analysis' => '过程控制人是生产过程中的质量责任人，应该落在生产工单上。',
            'assumptions' => ['过程控制人是公司内部员工'],
            'questions' => [
                ['id' => 'q1', 'text' => '过程控制人是否要审批工单？', 'options' => ['需要', '不需要'], 'recommended' => '需要'],
            ],
            'plan' => [
                'summary' => '在生产模块加入过程控制人',
                'items' => [['title' => '生产工单增加过程控制人', 'detail' => '新增人员字段']],
            ],
            'ops' => [
                ['op' => 'add_form', 'key' => 'frm_qc', 'name' => '过程检验记录', 'nodeType' => 'form', 'parentKey' => 'grp_prod', 'purpose' => '记录过程控制人检验结果'],
            ],
        ];
    }

    public function test_out_of_scope_ops_are_rejected_and_fed_back_until_the_model_fixes_them(): void
    {
        $session = $this->sessionAwaitingOutline();
        $scope = ['kind' => 'column', 'ids' => ['grp_prod']];

        // 第一版把表单加到了销售分组：越界
        $this->deepseek->pushJson($this->goodProposal(['ops' => [
            ['op' => 'add_form', 'key' => 'frm_qc', 'name' => '过程检验记录', 'nodeType' => 'form', 'parentKey' => 'grp_sales', 'purpose' => 'x'],
        ]]));
        // 第二版改对了
        $this->deepseek->pushJson($this->goodProposal());

        $proposal = app(ProposalService::class)->propose($session, '我们企业还会有过程控制人', $scope, 42);

        $this->assertCount(2, $this->deepseek->calls);
        $this->assertStringContainsString('不在用户选中的范围内', (string) $this->deepseek->lastRepairInstruction());

        $this->assertSame(AiGenProposal::STATUS_PENDING, $proposal->status);
        $this->assertSame(1, $proposal->version);
        $this->assertSame('grp_prod', $proposal->ops_json[0]['parentKey']);
        $this->assertCount(1, $proposal->questions_json);

        // 方案不改蓝图
        $this->assertCount(4, app(\App\Domain\Generation\Blueprint\BlueprintRepository::class)->latest($session->refresh())->columns());
        $this->assertSame(SessionPhase::Clarified, $session->refresh()->phaseOrDerived());

        // 对话里有一条挂着方案的消息
        $this->assertNotNull(AiGenMessage::query()->where('proposal_id', $proposal->id)->first());
    }

    public function test_answering_a_question_supersedes_and_reissues(): void
    {
        $session = $this->sessionAwaitingOutline();

        $this->deepseek->pushJson($this->goodProposal());
        $first = app(ProposalService::class)->propose($session, '我们企业还会有过程控制人', [], 42);

        // 模型重复问同一个问题也会被丢掉
        $this->deepseek->pushJson($this->goodProposal());
        $second = app(ProposalService::class)->answer($first, ['q1' => '不需要'], 42);

        $this->assertSame(AiGenProposal::STATUS_SUPERSEDED, $first->fresh()->status);
        $this->assertSame(2, $second->version);
        $this->assertSame(['q1' => '不需要'], $second->answers_json);
        $this->assertSame([], $second->questions_json);
        $this->assertStringContainsString('不需要', $this->deepseek->calls[1]['messages'][1]['content']);
    }

    public function test_accept_applies_ops_through_modify_commit(): void
    {
        $session = $this->sessionAwaitingOutline();

        $this->deepseek->pushJson($this->goodProposal());
        $proposal = app(ProposalService::class)->propose($session, '我们企业还会有过程控制人', [], 42);

        $result = app(ProposalService::class)->accept($proposal, 42);

        $this->assertSame([], $result['rejected']);
        $this->assertNotNull($result['record']);
        $this->assertSame(AiGenProposal::STATUS_ACCEPTED, $result['proposal']->status);
        $this->assertSame($result['record']->id, $result['proposal']->applied_blueprint_id);

        $session->refresh();
        $this->assertCount(5, app(\App\Domain\Generation\Blueprint\BlueprintRepository::class)->latest($session)->columns());
        // 目录还没确认时改完仍停在目录待确认，和直接修改一致
        $this->assertNull($result['resume_stage']);
        $this->assertSame(SessionPhase::Clarified, $session->phaseOrDerived());

        // 没有多出一次模型调用：同意不烧 token
        $this->assertCount(1, $this->deepseek->calls);
    }

    /** 「行政部也要审批」以「行」开头，不能当成同意 */
    public function test_words_that_only_start_like_an_answer_are_not_taken_as_accept_or_reject(): void
    {
        $session = $this->sessionAwaitingOutline();
        $this->deepseek->pushJson($this->goodProposal());
        app(ProposalService::class)->propose($session, '我们企业还会有过程控制人', [], 42);

        foreach (['行政部也要审批', '可以再加一张表', '取消必填'] as $said) {
            $this->deepseek->pushJson($this->goodProposal());
            $this->assertSame('proposal', app(ChatService::class)->chat($session->refresh(), $said, [], 42)['kind'], $said);
        }

        $this->assertSame('accepted', app(ChatService::class)->chat($session->refresh(), '可以，就这样', [], 42)['kind']);
    }

    public function test_accepting_twice_is_refused(): void
    {
        $session = $this->sessionAwaitingOutline();
        $this->deepseek->pushJson($this->goodProposal());
        $proposal = app(ProposalService::class)->propose($session, '加过程控制人', [], 42);
        app(ProposalService::class)->accept($proposal, 42);

        $this->expectException(\App\Domain\Generation\Exceptions\StageConflictException::class);
        app(ProposalService::class)->accept($proposal->fresh(), 42);
    }

    public function test_chat_with_pending_proposal_refines_it(): void
    {
        $session = $this->sessionAwaitingOutline();
        $this->deepseek->pushJson($this->goodProposal());
        $first = app(ProposalService::class)->propose($session, '我们企业还会有过程控制人', [], 42);

        $this->deepseek->pushJson($this->goodProposal(['analysis' => '按你的意见，过程控制人不单独建表。', 'ops' => [
            ['op' => 'add_form', 'key' => 'frm_qc2', 'name' => '过程检验', 'nodeType' => 'form', 'parentKey' => 'grp_prod', 'purpose' => 'x'],
        ]]));

        $out = app(ChatService::class)->chat($session, '不要单独建表，放到工单里就行', [], 42);

        $this->assertSame('proposal', $out['kind']);
        $this->assertSame(2, $out['proposal']->version);
        $this->assertSame(AiGenProposal::STATUS_SUPERSEDED, $first->fresh()->status);
        $this->assertStringContainsString('不要单独建表', $this->deepseek->calls[1]['messages'][1]['content']);
    }

    public function test_chat_with_pending_proposal_accepts_on_agreement_word(): void
    {
        $session = $this->sessionAwaitingOutline();
        $this->deepseek->pushJson($this->goodProposal());
        app(ProposalService::class)->propose($session, '我们企业还会有过程控制人', [], 42);

        $out = app(ChatService::class)->chat($session, '同意', [], 42);

        $this->assertSame('accepted', $out['kind']);
        $this->assertNotNull($out['blueprint_id']);
        $this->assertNull(app(ProposalService::class)->pending($session->refresh()));
    }

    public function test_chat_routes_business_statement_to_a_proposal(): void
    {
        $session = $this->sessionAwaitingOutline();

        // 规则对这句话不够自信，会问模型；模型说要出方案；接着是方案本身
        $this->deepseek->pushJson(['intent' => 'proposal_needed', 'confidence' => 0.9, 'reason' => '业务角色']);
        $this->deepseek->pushJson($this->goodProposal());

        $out = app(ChatService::class)->chat($session, '我们企业还会有过程控制人', [], 42);

        $this->assertSame('proposal', $out['kind']);
        $this->assertSame('proposal_needed', $out['intent']['kind']);
        $this->assertInstanceOf(AiGenProposal::class, $out['proposal']);
    }

    public function test_chat_routes_precise_edit_straight_to_modify(): void
    {
        $session = $this->sessionAwaitingOutline();

        // 选的是栏目而不是字段，规则不够自信会问一次模型
        $this->deepseek->pushJson(['intent' => 'quick_edit', 'confidence' => 0.95, 'reason' => '改名']);
        $this->deepseek->pushJson([
            'reply' => '已改名。',
            'needs_clarification' => false,
            'ops' => [['op' => 'rename_column', 'key' => 'frm_so', 'name' => '销售合同']],
        ]);

        $out = app(ChatService::class)->chat($session, '改名叫销售合同', ['kind' => 'column', 'ids' => ['frm_so'], 'formKey' => 'frm_so'], 42);

        $this->assertSame('edit', $out['kind']);
        $this->assertNotNull($out['blueprint_id']);
        $this->assertCount(2, $this->deepseek->calls);
    }
}
