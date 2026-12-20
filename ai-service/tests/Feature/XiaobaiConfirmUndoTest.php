<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Domain\Generation\Turn\TurnNarrator;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 对话入口接 A 组的两件事（A-执行真实性 §4.1 / §4.2）：
 *  - 一句话改动会丢东西时（ChangeGuard），当场摆出待确认方案（kind=proposal），不是「还需要您说得更具体一点」；
 *    口头「行吧先这样」「可以就这么办吧」照样算同意、执行；「不要」放弃、系统不动。
 *  - 「撤回」「改回去」「改错了，恢复」走 undoLastChange，不调模型；
 *    「不对」这类抱怨先认是上一步改的，问他要不要撤回，他回「可以」就撤。
 */
class XiaobaiConfirmUndoTest extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $llm;

    protected function setUp(): void
    {
        parent::setUp();
        ModelHealth::forgetMemo();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([], 404)]);
        config(['ai_models.providers.kimi.api_key' => '', 'ai_models.providers.zhipu.api_key' => '']);
        $this->llm = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->llm);
    }

    public function test_a_destructive_edit_shows_the_card_instead_of_asking_for_details(): void
    {
        $s = $this->wipeTheChain();

        [$out] = $this->wipeTheChainOut();
        $this->assertSame('proposal', $out['kind']);
        $this->assertFalse($out['needs_clarification']);
        $this->assertInstanceOf(AiGenProposal::class, $out['proposal']);
        $this->assertSame(AiGenProposal::STATUS_PENDING, $out['proposal']->status);
        $this->assertNotSame([], $out['confirm_losses']);
        $this->assertStringContainsString('这样改会丢掉下面这些', $out['reply']);
        $this->assertCount(3, $this->nodes($s));
    }

    public function test_spoken_okays_run_the_destructive_edit(): void
    {
        foreach (['可以', '行吧先这样', '可以就这么办吧'] as $said) {
            $s = $this->wipeTheChain();
            $this->wipeTheChainOut();
            $calls = count($this->llm->calls);

            $out = app(ChatService::class)->chat($s->refresh(), $said, [], 42);

            $this->assertSame('accepted', $out['kind'], $said);
            $this->assertCount($calls, $this->llm->calls, $said.'：确认后照存好的改法执行，不再调模型');
            $this->assertSame('two_level', $this->latest($s)->approvalFlows()[0]['pattern_code'], $said);
        }
    }

    public function test_no_drops_the_destructive_edit(): void
    {
        $s = $this->wipeTheChain();
        $this->wipeTheChainOut();

        $out = app(ChatService::class)->chat($s->refresh(), '不要', [], 42);

        $this->assertSame('rejected', $out['kind']);
        $this->assertCount(3, $this->nodes($s));
        $this->assertSame('owner_then_leader', $this->latest($s)->approvalFlows()[0]['pattern_code']);
    }

    public function test_undo_sayings_route_to_undo_and_ignore_features(): void
    {
        foreach (['撤回', '改回去', '改错了，恢复', '刚才那个不要了，改回原来的', '退回上一步', '还原吧'] as $said) {
            $this->assertTrue(IntentRouter::wantsUndo($said), $said);
        }
        foreach (['提交了还能撤回吗', '让他们提交后能撤回', '加个撤回按钮', '不合格退回整改人', '把整改单的状态恢复成待整改那条数据'] as $said) {
            $this->assertFalse(IntentRouter::wantsUndo($said), $said);
        }
    }

    public function test_saying_undo_reverts_the_last_change_without_the_model(): void
    {
        $s = $this->store();
        $this->makePhotoRequired($s);
        $calls = count($this->llm->calls);

        $out = app(ChatService::class)->chat($s->refresh(), '改错了，恢复', [], 42);

        $this->assertSame('edit', $out['kind']);
        $this->assertSame('undo', $out['intent']['kind']);
        $this->assertTrue($out['intent']['reverted']);
        $this->assertStringContainsString('已撤回上一步的改动', $out['reply']);
        $this->assertCount($calls, $this->llm->calls, '撤回不调模型');
        $this->assertFalse((bool) ($this->field($s, '整改后照片')['required'] ?? false));
        $this->assertNotNull($out['version']);
    }

    public function test_undo_with_nothing_to_undo_says_so(): void
    {
        $s = $this->store();

        $out = app(ChatService::class)->chat($s, '撤回', [], 42);

        $this->assertSame('question', $out['kind']);
        $this->assertSame('最近没有可以撤回的改动。', $out['reply']);
    }

    public function test_complaint_owns_the_last_change_and_yes_undoes_it(): void
    {
        $s = $this->store();
        $this->makePhotoRequired($s);

        // 模型判「说不清」，规则给的是先猜：认是上一步改的，问要不要撤回
        $this->llm->pushJson(['intent' => 'clarify_needed', 'confidence' => 0.6, 'reason' => '不知道指哪', 'reply' => '']);
        $out = app(ChatService::class)->chat($s->refresh(), '不对', [], 42);

        $this->assertSame('clarify', $out['kind']);
        $this->assertStringStartsWith('这是我上一步改的：「整改单」的「整改后照片」改为必填', $out['reply']);
        $this->assertStringEndsWith('要我现在直接撤回吗？', $out['reply']);

        $calls = count($this->llm->calls);
        $yes = app(ChatService::class)->chat($s->refresh(), '可以', [], 42);

        $this->assertSame('undo', $yes['intent']['kind']);
        $this->assertTrue($yes['intent']['reverted']);
        $this->assertCount($calls, $this->llm->calls);
        $this->assertFalse((bool) ($this->field($s, '整改后照片')['required'] ?? false));
    }

    /** 已发布系统撤回会丢东西：先列出来；回「可以 / 确定 / 行 / 好」就撤，不交给模型重改（A-执行真实性 §7） */
    public function test_published_undo_confirm_accepts_plain_okays(): void
    {
        foreach (['可以', '确定', '行', '好'] as $said) {
            $s = $this->publishedWithReviewer();

            $ask = app(ChatService::class)->chat($s->refresh(), '撤回', [], 42);
            $this->assertSame('undo', $ask['intent']['kind'], $said);
            $this->assertTrue($ask['intent']['needs_confirm'], $said);
            $this->assertFalse($ask['intent']['reverted'], $said);
            $this->assertStringContainsString('「复查人」', $ask['reply']);
            $this->assertNotNull($this->field($s, '复查人'), $said.'：先不动');

            $calls = count($this->llm->calls);
            $out = app(ChatService::class)->chat($s->refresh(), $said, [], 42);

            $this->assertSame('undo', $out['intent']['kind'], $said);
            $this->assertTrue($out['intent']['reverted'], $said);
            $this->assertSame('edit', $out['kind'], $said);
            $this->assertCount($calls, $this->llm->calls, $said.'：确认撤回不调模型');
            $this->assertNull($this->field($s, '复查人'), $said);
        }
    }

    public function test_published_undo_confirm_no_keeps_everything(): void
    {
        foreach (['不要', '算了', '不撤了'] as $said) {
            $s = $this->publishedWithReviewer();
            app(ChatService::class)->chat($s->refresh(), '撤回', [], 42);
            $calls = count($this->llm->calls);

            $out = app(ChatService::class)->chat($s->refresh(), $said, [], 42);

            $this->assertSame('ack', $out['intent']['kind'], $said);
            $this->assertStringContainsString('不撤了', $out['reply']);
            $this->assertCount($calls, $this->llm->calls, $said);
            $this->assertNotNull($this->field($s, '复查人'), $said);
        }
    }

    /**
     * 开发服复测 R13→R14：真实回合里，用户这句话先被记下，紧跟着记一条本回合的状态行（「正在分析您的修改意见」），
     * 对话历史最后一条「AI」其实是状态行。认「上一句问的是不是撤回」时要跳过它，只看 AI 真正的回复。
     */
    public function test_yes_to_undo_still_undoes_when_status_lines_sit_in_the_history(): void
    {
        $s = $this->store();
        $this->makePhotoRequired($s);

        $this->llm->pushJson(['intent' => 'clarify_needed', 'confidence' => 0.6, 'reason' => '不知道指哪', 'reply' => '']);
        $own = app(ChatService::class)->chat($s->refresh(), '改错了', [], 42);
        $this->assertStringEndsWith('要我现在直接撤回吗？', $own['reply']);
        $this->assertSame('own_up', $own['status_hint']);
        $this->assertSame('已说明上一步改了什么，等您决定要不要撤回', TurnNarrator::chatDoneStatus($own['kind'], $own['status_hint']));
        // 上一回合的状态行（收尾改成了「还需要您说得更具体一点」那类话）；故意放在回复后面，比真实顺序更难认
        $this->statusLine($s, TurnNarrator::chatDoneStatus('clarify'));

        $this->say($s, '可以');
        $this->statusLine($s, TurnNarrator::ANALYZING_INSTRUCTION);
        $calls = count($this->llm->calls);
        $yes = app(ChatService::class)->chat($s->refresh(), '可以', [], 42);

        $this->assertSame('undo', $yes['intent']['kind'], '历史里夹着状态行也要认出上一句在问撤回');
        $this->assertTrue($yes['intent']['reverted']);
        $this->assertSame('undone', $yes['status_hint']);
        $this->assertCount($calls, $this->llm->calls, '不交给模型重改');
        $this->assertFalse((bool) ($this->field($s, '整改后照片')['required'] ?? false));
    }

    public function test_status_line_follows_what_the_reply_actually_is(): void
    {
        $this->assertSame('cannot', ChatService::clarifyHint('到期提醒这一步在对话里还做不了，可以在「消息提醒」里设置。'));
        $this->assertSame('own_up', ChatService::clarifyHint('这是我上一步改的：「整改单」的「整改后照片」改为必填。要我现在直接撤回吗？'));
        $this->assertSame('explained', ChatService::clarifyHint('现在已经是这样了：付款方式只能选现金、微信、支付宝。'));
        $this->assertSame('', ChatService::clarifyHint('我建议把「付款方式」改成只能选：现金、微信、支付宝。这样改，可以吗？'));
        $this->assertSame('这一项对话里还做不了，已说明替代办法', TurnNarrator::chatDoneStatus('clarify', 'cannot'));
        $this->assertSame('还需要您说得更具体一点', TurnNarrator::chatDoneStatus('clarify', ''));
        $this->assertSame('撤回前请您确认', TurnNarrator::chatDoneStatus('question', 'undo_confirm'));
    }

    // ---------------------------------------------------------------------

    /**
     * 前端发来的话先被记下（StudioSender），回合才开始。测试里没有回合，ChatService 会再记一条同样的话，
     * 所以只在最后那一回合用，免得「刚才」的改动被多出来的用户话挤出 LastChange 的三句窗口。
     */
    private function say(AiGenSession $s, string $text): void
    {
        app(SessionService::class)->recordUserSay($s->refresh(), $s->stage, $text, []);
    }

    /** 回合的状态行：role=system、算对话，和 TurnStream 写的一样 */
    private function statusLine(AiGenSession $s, string $text): void
    {
        AiGenMessage::query()->create([
            'session_id' => $s->id, 'stage' => $s->refresh()->stage->value, 'role' => 'system',
            'kind' => 'status', 'is_conversation' => true, 'content' => $text, 'payload_json' => ['lines' => [['text' => $text]]],
        ]);
    }

    private function publishedWithReviewer(): AiGenSession
    {
        $s = $this->store();
        $s->update(['phase' => SessionPhase::Published->value]);
        $this->llm->pushJson(['reply' => '加好了', 'needs_clarification' => false, 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_fix', 'field' => ['key' => 'reviewer', 'label' => '复查人', 'type' => 'member_picker']],
        ]]);
        app(\App\Domain\Generation\Modify\ModifyService::class)->modify($s->refresh(), '整改单加个复查人', [], 42);
        $this->assertNotNull($this->field($s, '复查人'));

        return $s->refresh();
    }

    private function wipeTheChain(): AiGenSession
    {
        return $this->store();
    }

    /** 「批的人太多了」→ 模型整条换骨架，会丢掉三步：对话入口应当摆出确认卡 */
    private function wipeTheChainOut(): array
    {
        $s = AiGenSession::query()->latest('id')->firstOrFail();
        $this->llm->pushJson(['intent' => 'quick_edit', 'confidence' => 0.85, 'reason' => '精简审批', 'reply' => '']);
        $this->llm->pushJson(['reply' => '已压缩为两级', 'ops' => [
            ['op' => 'set_pattern', 'formKey' => 'frm_fix', 'patternCode' => 'two_level', 'params' => []],
        ]]);

        $out = app(ChatService::class)->chat($s, '批的人太多了，一张单子要过好几个人', [], 42);

        return [$out, $out['proposal']];
    }

    private function makePhotoRequired(AiGenSession $s): void
    {
        $this->llm->pushJson(['intent' => 'quick_edit', 'confidence' => 0.85, 'reason' => '必填', 'reply' => '']);
        $this->llm->pushJson(['reply' => '好', 'ops' => [
            ['op' => 'update_field', 'formKey' => 'frm_fix', 'fieldId' => $this->field($s, '整改后照片')['id'], 'set' => ['required' => true]],
        ]]);
        $out = app(ChatService::class)->chat($s->refresh(), '整改后照片要必须传', [], 42);
        $this->assertSame('edit', $out['kind'], $out['reply']);
        $this->assertTrue((bool) $this->field($s, '整改后照片')['required']);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);
    }

    private function nodes(AiGenSession $s): array
    {
        return $this->latest($s)->approvalFlows()[0]['flow']['nodes'];
    }

    private function latest(AiGenSession $s): Blueprint
    {
        return app(BlueprintRepository::class)->latest($s->refresh());
    }

    private function field(AiGenSession $s, string $label): ?array
    {
        return collect($this->latest($s)->fields('frm_fix'))->firstWhere('label', $label);
    }

    private function store(string $flow = 'frozen'): AiGenSession
    {
        $sessions = app(SessionService::class);
        $s = $sessions->create(7, 42, '门店巡检与整改管理', SessionMode::Studio);
        $outline = ['app' => ['name' => '门店巡检与整改管理'], 'modules' => [['key' => 'store', 'name' => '门店巡检']], 'columns' => [
            ['key' => 'grp_store', 'name' => '门店巡检', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'frm_insp', 'name' => '巡检记录', 'node_type' => 'form', 'parent_key' => 'grp_store'],
            ['key' => 'frm_fix', 'name' => '整改单', 'node_type' => 'flow_form', 'parent_key' => 'grp_store'],
        ]];

        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, Blueprint::fromArray($outline), 42);
            $sessions->confirmStage($s, 42);
        }

        $norm = static fn (array $f): array => (new FieldNormalizer)->normalize($f)['fields'];
        $insp = $norm([
            ['key' => 'store', 'label' => '门店名称', 'type' => 'input_text', 'required' => true],
            ['key' => 'day', 'label' => '巡检日期', 'type' => 'date_time'],
            ['key' => 'sup', 'label' => '督导', 'type' => 'member_picker'],
            ['key' => 'items', 'label' => '问题明细', 'type' => 'subform', 'children' => [
                ['key' => 'desc', 'label' => '问题描述', 'type' => 'textarea'],
                ['key' => 'photo', 'label' => '现场照片', 'type' => 'image_upload'],
                ['key' => 'cat', 'label' => '问题类别', 'type' => 'select', 'options' => ['卫生', '陈列', '安全']],
            ]],
            ['key' => 'memo', 'label' => '备注', 'type' => 'textarea'],
        ]);
        $fix = $norm([
            ['key' => 'no', 'label' => '整改单号', 'type' => 'input_text'],
            ['key' => 'problem', 'label' => '问题描述', 'type' => 'textarea', 'required' => true],
            ['key' => 'owner', 'label' => '整改责任人', 'type' => 'member_picker', 'required' => true],
            ['key' => 'region', 'label' => '区域经理', 'type' => 'member_picker'],
            ['key' => 'due', 'label' => '截止日期', 'type' => 'date_time'],
            ['key' => 'measure', 'label' => '整改措施', 'type' => 'textarea'],
            ['key' => 'after', 'label' => '整改后照片', 'type' => 'image_upload'],
            ['key' => 'cost', 'label' => '整改费用', 'type' => 'number'],
        ]);

        $byLabel = array_column($fix, null, 'label');
        $member = static fn (string $label): array => ['mode' => 'memberField', 'members' => [], 'roles' => [], 'memberFieldId' => $byLabel[$label]['id'], 'memberFieldLabel' => $label, 'memberFieldMulti' => false, 'deptLeaderLevel' => 1, 'strategy' => 'all'];
        $node = static fn (string $id, string $name, array $approver): array => ['id' => $id, 'type' => 'approval', 'name' => $name, 'approver' => $approver, 'cc' => [], 'fields' => [],
            'buttons' => [['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true]], 'advanced' => [], 'signature' => ['enabled' => false, 'required' => false]];

        $approval = $flow === 'frozen'
            ? ['__columnKey' => 'frm_fix', 'form_name' => '整改单', 'pattern_code' => 'owner_then_leader', 'params' => [], '__frozen' => true, 'flow' => ['nodes' => [
                $node('appr_1', '区域经理分派', $member('区域经理')),
                $node('appr_2', '整改责任人提交整改结果', $member('整改责任人')),
                $node('appr_3', '区域经理审核', $member('区域经理')),
            ], 'settings' => ['revokeRule' => 'before_approve']]]
            : ['__columnKey' => 'frm_fix', 'form_name' => '整改单', 'pattern_code' => 'two_level', 'params' => [], 'flow' => ['nodes' => [], 'settings' => []]];

        $blueprint = Blueprint::fromArray($outline)->with('forms', [
            'frm_insp' => FormDocumentFactory::make('巡检记录', $insp),
            'frm_fix' => FormDocumentFactory::make('整改单', $fix),
        ])->with('approval_flows', [$approval]);

        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, $blueprint, 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);

        return $s->refresh();
    }
}
