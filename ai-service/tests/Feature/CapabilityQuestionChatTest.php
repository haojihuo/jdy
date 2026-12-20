<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 狠测 P10：「业主能不能自己扫个码就报修？超过一天没人派的单子给我发个短信提醒」被判成出方案，模型交空操作，
 * 驳回两轮后整轮失败，客户一个字的答复都没收到。这里守住：
 *  - 这类话直接当提问，不出方案、不改系统；
 *  - 模型答得好就用模型的（它拿到了核实过的说法）；模型挂了、答空、说「已经配好」都换成核实过的说法；
 *  - 就算走到了改动 / 出方案、那一步失败了，只要问的是平台能力，也回一段人话，会话不留在「失败」。
 */
class CapabilityQuestionChatTest extends TestCase
{
    use RefreshDatabase;

    private const B1 = '业主能不能自己扫个码就报修 不用打电话？还有超过一天没人派的单子 给我发个短信提醒';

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

    public function test_b1_is_answered_as_a_question_with_one_model_call_and_no_proposal(): void
    {
        $s = $this->repairSession();
        $this->llm->respondWith(static fn (array $messages): array => ['reply' => '员工可以扫码填，业主要用「问卷管理」；短信做不到，提醒在「消息推送设置」里配。']);

        $out = app(ChatService::class)->chat($s, self::B1, [], 42);

        $this->assertSame('question', $out['kind']);
        $this->assertSame(IntentRouter::CAPABILITY_QUESTION, $out['intent']['reason']);
        $this->assertNull($out['proposal']);
        $this->assertSame(0, AiGenProposal::query()->where('session_id', $s->id)->count());
        $this->assertCount(1, $this->llm->calls, '只答一次，不再先分类、再出方案');
        $this->assertStringContainsString('问卷管理', $out['reply']);

        // 模型拿到了核实过的说法和单子现在的样子
        $prompt = (string) $this->llm->calls[0]['messages'][1]['content'];
        $this->assertStringContainsString('核实过的说法', $prompt);
        $this->assertStringContainsString('不会自动进这套系统', $prompt);
        $this->assertStringContainsString('相关单子现在的样子', $prompt);
    }

    public function test_model_failure_still_gets_a_plain_answer(): void
    {
        $s = $this->repairSession();
        $this->llm->respondWith(static fn (array $messages): string => '这不是 JSON');

        $out = app(ChatService::class)->chat($s, self::B1, [], 42);

        $this->assertSame('question', $out['kind']);
        $this->assertStringContainsString('问卷管理', $out['reply']);
        $this->assertStringContainsString('短信：做不到', $out['reply']);
        $this->assertStringContainsString('消息推送设置', $out['reply']);
        $this->assertSame($out['reply'], AiGenMessage::query()->where('session_id', $s->id)->where('role', 'system')->latest('id')->value('content'));
    }

    public function test_model_claiming_it_configured_sms_is_replaced(): void
    {
        $s = $this->repairSession();
        $this->llm->respondWith(static fn (array $messages): array => ['reply' => '已经帮您配好了短信提醒和扫码报修。']);

        $out = app(ChatService::class)->chat($s, self::B1, [], 42);

        $this->assertStringNotContainsString('配好了', $out['reply']);
        $this->assertStringContainsString('短信：做不到', $out['reply']);
    }

    /** 不是问句、被模型判成出方案，方案那一步几轮都交不出能用的操作：照实说系统没变 + 这几样能做到哪一步 */
    public function test_failed_proposal_about_a_capability_falls_back_to_an_answer(): void
    {
        $s = $this->repairSession();
        $this->llm->respondWith(static function (array $messages): array {
            $system = (string) ($messages[0]['content'] ?? '');

            if (str_contains($system, '意图分类器')) {
                return ['thinking' => '要新增入口', 'intent' => 'proposal_needed', 'confidence' => 0.82, 'reason' => '扫码自助报修是新增对外入口'];
            }

            return ['analysis' => '加扫码报修。', 'assumptions' => [], 'questions' => [], 'plan' => ['summary' => '扫码报修', 'items' => [['title' => '扫码报修', 'detail' => '业主扫码']]], 'ops' => [['op' => '']]];
        });

        $out = app(ChatService::class)->chat($s, '业主自己扫码报修，超过一天没人派的单子给我发短信提醒', [], 42);

        $this->assertSame('question', $out['kind']);
        $this->assertStringStartsWith('这次没改成，系统里没有任何改动。', $out['reply']);
        $this->assertStringContainsString('问卷管理', $out['reply']);
        $this->assertNotSame(SessionStatus::Failed, $s->refresh()->status);
    }

    /** 改动那一步失败（会话被标成失败）也一样兜底，并把会话放回原来的状态 */
    public function test_failed_quick_edit_about_a_capability_falls_back_and_releases_the_session(): void
    {
        $s = $this->repairSession();
        $before = $s->status;
        $this->llm->respondWith(static function (array $messages): array {
            $system = (string) ($messages[0]['content'] ?? '');

            if (str_contains($system, '意图分类器')) {
                return ['thinking' => '改报修单', 'intent' => 'quick_edit', 'confidence' => 0.8, 'reason' => '改报修单'];
            }

            return ['reply' => '已加扫码', 'needs_clarification' => false, 'ops' => [['op' => 'add_qrcode']]];
        });

        $out = app(ChatService::class)->chat($s, '报修单加个扫码报修，超时没派的发短信提醒我', [], 42);

        $this->assertSame('question', $out['kind']);
        $this->assertStringStartsWith('这次没改成', $out['reply']);
        $this->assertStringContainsString('二维码设置', $out['reply']);
        $this->assertSame($before, $s->refresh()->status);
    }

    /** 话里没有平台能力的失败照旧抛给回合（「AI 试了几次都没做对」由回合收尾） */
    public function test_failure_without_a_capability_is_not_swallowed(): void
    {
        $s = $this->repairSession();
        $this->llm->respondWith(static function (array $messages): array {
            if (str_contains((string) ($messages[0]['content'] ?? ''), '意图分类器')) {
                return ['thinking' => '拆表', 'intent' => 'quick_edit', 'confidence' => 0.8, 'reason' => '拆表'];
            }

            return ['reply' => '拆好了', 'needs_clarification' => false, 'ops' => [['op' => 'split_form']]];
        });

        $this->expectException(GenerationFailedException::class);

        app(ChatService::class)->chat($s, '派单与完工这张单子太长了，拆开吧，派单归派单 完工归完工', [], 42);
    }

    /** 狠测 P3：正常改「派单与完工」里的东西，不再附「自动派单做不到」 */
    public function test_editing_the_dispatch_form_does_not_mention_auto_dispatch(): void
    {
        $s = $this->repairSession();
        $workerId = collect(app(\App\Domain\Generation\Blueprint\BlueprintRepository::class)->latest($s)->fields('frm_dispatch'))->firstWhere('label', '维修师傅')['id'];
        $this->llm->respondWith(static function (array $messages) use ($workerId): array {
            if (str_contains((string) ($messages[0]['content'] ?? ''), '意图分类器')) {
                return ['thinking' => '改师傅', 'intent' => 'quick_edit', 'confidence' => 0.8, 'reason' => '改师傅'];
            }

            return ['reply' => '把派单与完工的维修师傅改成了必填，派单时一定要选。', 'needs_clarification' => false, 'ops' => [
                ['op' => 'update_field', 'formKey' => 'frm_dispatch', 'fieldId' => $workerId, 'set' => ['required' => true]],
            ]];
        });

        $out = app(ChatService::class)->chat($s, '派单那张 维修师傅那一栏 派单的时候必须选', [], 42);

        $this->assertSame('edit', $out['kind'], (string) $out['reply']);
        $this->assertStringNotContainsString('自动派单', $out['reply']);
        $this->assertStringNotContainsString('没做到', $out['reply']);
    }

    private function repairSession(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $s = $sessions->create(7, 42, '物业报修管理', SessionMode::Studio);
        $outline = ['app' => ['name' => '物业报修管理'], 'modules' => [['key' => 'repair', 'name' => '报修']], 'columns' => [
            ['key' => 'grp_repair', 'name' => '报修管理', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'frm_order', 'name' => '报修单', 'node_type' => 'form', 'parent_key' => 'grp_repair'],
            ['key' => 'frm_dispatch', 'name' => '派单与完工', 'node_type' => 'flow_form', 'parent_key' => 'grp_repair'],
        ]];

        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, Blueprint::fromArray($outline), 42);
            $sessions->confirmStage($s, 42);
        }

        $norm = static fn (array $f): array => (new FieldNormalizer)->normalize($f)['fields'];
        $order = $norm([
            ['key' => 'owner', 'label' => '业主姓名', 'type' => 'input_text', 'required' => true],
            ['key' => 'room', 'label' => '房号', 'type' => 'input_text'],
            ['key' => 'desc', 'label' => '报修内容', 'type' => 'textarea'],
            ['key' => 'status', 'label' => '单据状态', 'type' => 'select', 'options' => ['待派单', '维修中', '已完工']],
        ]);
        $dispatch = $norm([
            ['key' => 'time', 'label' => '派单时间', 'type' => 'date_time'],
            ['key' => 'worker', 'label' => '维修师傅', 'type' => 'member_picker'],
            ['key' => 'done', 'label' => '完工时间', 'type' => 'date_time'],
            ['key' => 'items', 'label' => '用料明细', 'type' => 'subform', 'children' => [
                ['key' => 'mat', 'label' => '材料名称', 'type' => 'input_text'],
                ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
            ]],
        ]);
        $byLabel = array_column($dispatch, null, 'label');
        $approval = ['__columnKey' => 'frm_dispatch', 'form_name' => '派单与完工', 'pattern_code' => 'one_level', 'params' => [], '__frozen' => true, 'flow' => ['nodes' => [
            ['id' => 'appr_1', 'type' => 'approval', 'name' => '维修师傅处理', 'cc' => [], 'fields' => [], 'advanced' => [], 'signature' => ['enabled' => false, 'required' => false],
                'approver' => ['mode' => 'memberField', 'members' => [], 'roles' => [], 'memberFieldId' => $byLabel['维修师傅']['id'], 'memberFieldLabel' => '维修师傅', 'memberFieldMulti' => false, 'deptLeaderLevel' => 1, 'strategy' => 'all'],
                'buttons' => [['key' => 'approve', 'name' => '同意', 'label' => '同意', 'enabled' => true]]],
        ], 'settings' => ['revokeRule' => 'before_approve']]];

        $blueprint = Blueprint::fromArray($outline)->with('forms', [
            'frm_order' => FormDocumentFactory::make('报修单', $order),
            'frm_dispatch' => FormDocumentFactory::make('派单与完工', $dispatch),
        ])->with('approval_flows', [$approval]);

        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, $blueprint, 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);

        return $s->refresh();
    }
}
