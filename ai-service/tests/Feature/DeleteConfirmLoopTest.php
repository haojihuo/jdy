<?php

namespace Tests\Feature;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 狠测报告 20261217 · P4 删除确认死循环（会话 36 的 M1，用原话复现，假模型）。
 *
 * 原来：出卡时和同意时拿来判断「点没点名」的原话不一样，卡上的确认记录永远对不上；
 * 「行」「点同意」都 accept_failed，前后 6 次才删掉。
 * 现在：同意按卡片自己的标识（方案 id + 改动指纹）认；对着丢失卡说「其他删」「删吧」「可以 可以 删吧」都一次生效。
 */
class DeleteConfirmLoopTest extends TestCase
{
    use RefreshDatabase;

    private const M1A = '报修单上怎么也有派单时间 师傅 完工啥的，前台接电话的时候哪知道这些，弄掉';

    private const M1B = '状态那个留着吧 我要看哪些单子还没派，其他删';

    /** 「派单」「完工」「单据状态」「维修结果」「维修费用」这些是派单之后才有的 */
    private const DISPATCH_FIELDS = ['单据状态', '派单时间', '维修师傅', '完工时间', '完工照片', '维修结果', '维修费用'];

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

    public function test_the_first_card_only_lists_what_the_customer_did_not_name(): void
    {
        $s = $this->repairSystem();
        $card = $this->m1a($s);

        $this->assertSame(AiGenProposal::STATUS_PENDING, $card->status);
        $text = (string) $card->analysis_json['analysis'];
        // 「派单时间」念了全名，「师傅」「完工」念了简称：都算点名，不再问
        foreach (['单据状态', '维修结果', '维修费用'] as $label) {
            $this->assertStringContainsString('「'.$label.'」', $text, $label);
        }
        foreach (['派单时间', '维修师傅', '完工时间', '完工照片'] as $label) {
            $this->assertStringNotContainsString('「'.$label.'」这一项', $text, $label);
        }
        $this->assertCount(9, $this->labels($s), '出卡时一处都没改');
        $this->assertCount(3, $card->analysis_json['confirmed_losses']);
    }

    /** 期望：客户说一次「其他删」就是同意，当场删掉，不再出一张卡等他说「行」 */
    public function test_keep_the_status_and_delete_the_rest_runs_at_once(): void
    {
        $s = $this->repairSystem();
        $this->m1a($s);
        $this->pushProposalWithoutStatus($s, '注意，同意后会丢掉这些：');
        $calls = count($this->llm->calls);

        $out = app(ChatService::class)->chat($s->refresh(), self::M1B, [], 42);

        $this->assertSame('accepted', $out['kind'], $out['reply']);
        $this->assertSame('refine_then_accept', $out['intent']['kind']);
        $this->assertCount($calls + 1, $this->llm->calls, '只有出新一版那一次调用');
        $this->assertSame(['报修人', '报修内容', '单据状态'], $this->labels($s));

        // 模型照抄的空标题不上卡
        $v2 = AiGenProposal::query()->where('session_id', $s->id)->where('version', 2)->firstOrFail();
        $this->assertStringNotContainsString('注意，同意后会丢掉这些', (string) $v2->analysis_json['analysis']);
    }

    /** 新一版还是一张卡时，「行」「可以 可以 删吧」「删吧」、点「同意」都一次生效，不再 accept_failed */
    public function test_every_way_of_saying_yes_works_on_the_first_try(): void
    {
        foreach (['行', '可以 可以 删吧', '删吧', '同意', '(点同意)'] as $said) {
            $s = $this->repairSystem();
            $this->m1a($s);
            // 这一句没说删：新一版要丢的还得列出来
            $this->pushProposalWithoutStatus($s, '');
            $card = app(ChatService::class)->chat($s->refresh(), '状态那个留着吧 我要看哪些单子还没派', [], 42);
            $this->assertSame('proposal', $card['kind'], $said);
            $analysis = (string) $card['proposal']->analysis_json['analysis'];
            $this->assertStringContainsString("注意，同意后会丢掉这些：\n1. ", $analysis, $said.'：要丢的列出来，标题下面不是空的');
            $this->assertStringNotContainsString('「单据状态」', $analysis, $said);
            $calls = count($this->llm->calls);

            $out = $said === '(点同意)'
                ? app(ChatService::class)->acceptedPayload(app(ProposalService::class)->accept($card['proposal']->fresh(), 42))
                : app(ChatService::class)->chat($s->refresh(), $said, [], 42);

            $this->assertSame('accepted', $out['kind'], $said.'：'.$out['reply']);
            $this->assertSame([], $out['rejected'], $said);
            $this->assertCount($calls, $this->llm->calls, $said.'：同意不调模型');
            $this->assertSame(['报修人', '报修内容', '单据状态'], $this->labels($s), $said);
        }
    }

    public function test_a_loss_card_straight_from_the_edit_accepts_plain_yes(): void
    {
        foreach (['行', '可以 可以 删吧', '都删了吧'] as $said) {
            $s = $this->repairSystem();
            $this->m1a($s);
            $calls = count($this->llm->calls);

            $out = app(ChatService::class)->chat($s->refresh(), $said, [], 42);

            $this->assertSame('accepted', $out['kind'], $said.'：'.$out['reply']);
            $this->assertCount($calls, $this->llm->calls, $said);
            $this->assertSame(['报修人', '报修内容'], $this->labels($s), $said);
        }
    }

    /** 老卡片（没记改动指纹）照旧按丢失项比对：系统在出卡后又被改过一处无关的，「行」照样一次执行 */
    public function test_an_old_card_without_a_fingerprint_still_runs_on_yes(): void
    {
        $s = $this->repairSystem();
        $card = $this->m1a($s);
        $card->update(['status' => AiGenProposal::STATUS_SUPERSEDED]);
        $this->llm->pushJson(['reply' => '好', 'needs_clarification' => false, 'ops' => [
            ['op' => 'add_field', 'formKey' => 'frm_repair', 'field' => ['key' => 'phone', 'label' => '联系电话', 'type' => 'input_text']],
        ]]);
        app(ModifyService::class)->modify($s->refresh(), '报修单加个联系电话', [], 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);
        $analysis = $card->analysis_json;
        unset($analysis['change_fp'], $analysis['said']);
        $card->update(['status' => AiGenProposal::STATUS_PENDING, 'analysis_json' => $analysis]);

        $out = app(ChatService::class)->chat($s->refresh(), '行', [], 42);

        $this->assertSame('accepted', $out['kind'], $out['reply']);
        $this->assertSame(['报修人', '报修内容', '联系电话'], $this->labels($s));
    }

    public function test_answer_to_a_loss_card(): void
    {
        foreach (['可以 可以 删吧', '删吧', '都删了吧', '删掉删掉', '行，删吧'] as $said) {
            $this->assertSame('accept', ChatService::answerToProposal($said, true)['verdict'], $said);
        }
        foreach (['其他删', '把备注也删了', '状态那个留着吧 我要看哪些单子还没派，其他删'] as $said) {
            $this->assertNull(ChatService::answerToProposal($said, true)['verdict'], $said);
        }
        // 不是丢失卡时「删吧」不算同意（不知道删什么）
        $this->assertNull(ChatService::answerToProposal('删吧')['verdict']);
    }

    public function test_copied_disclosure_is_stripped_from_the_model_text(): void
    {
        $this->assertSame('只删派单之后的项。', ProposalService::withoutDisclosure("只删派单之后的项。\n\n注意，同意后会丢掉这些："));
        $this->assertSame('好的', ProposalService::withoutDisclosure("好的\n先说清楚，下面这些做不到或者这版方案里没有：\n- 自动派单"));
    }

    // ---------------------------------------------------------------------

    /** M1a：模型连客户没提的「单据状态」「维修结果」「维修费用」也一起删 → 停在丢失卡上 */
    private function m1a(AiGenSession $s): AiGenProposal
    {
        $this->llm->pushJson(['reply' => '把派单后才有的几项去掉', 'needs_clarification' => false, 'ops' => array_map(
            fn (string $label): array => ['op' => 'remove_field', 'formKey' => 'frm_repair', 'fieldId' => $this->field($s, $label)['id']],
            self::DISPATCH_FIELDS,
        )]);

        $result = app(ModifyService::class)->modify($s->refresh(), self::M1A, [], 42);
        $this->assertInstanceOf(AiGenProposal::class, $result['proposal'] ?? null, (string) $result['reply']);

        return $result['proposal'];
    }

    /** 新一版方案：「单据状态」留着，其余 6 项删掉 */
    private function pushProposalWithoutStatus(AiGenSession $s, string $copiedHeading): void
    {
        $remove = array_values(array_diff(self::DISPATCH_FIELDS, ['单据状态']));
        $this->llm->pushJson([
            'analysis' => '单据状态留着看哪些还没派，派单之后才有的 6 项删掉。'.($copiedHeading !== '' ? "\n\n".$copiedHeading : ''),
            'assumptions' => [],
            'questions' => [],
            'plan' => ['summary' => '报修单只留前台接电话时能填的', 'items' => [['title' => '删掉派单之后才有的 6 项', 'detail' => implode('、', $remove)]]],
            'ops' => array_map(fn (string $label): array => ['op' => 'remove_field', 'formKey' => 'frm_repair', 'fieldId' => $this->field($s, $label)['id']], $remove),
        ]);
    }

    /** @return list<string> */
    private function labels(AiGenSession $s): array
    {
        return array_values(array_map(static fn (array $f): string => (string) $f['label'], app(BlueprintRepository::class)->latest($s->refresh())->fields('frm_repair')));
    }

    private function field(AiGenSession $s, string $label): ?array
    {
        return collect(app(BlueprintRepository::class)->latest($s->refresh())->fields('frm_repair'))->firstWhere('label', $label);
    }

    private function repairSystem(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $s = $sessions->create(7, 42, '物业报修管理', SessionMode::Studio);
        $outline = ['app' => ['name' => '物业报修管理'], 'modules' => [['key' => 'repair', 'name' => '报修']], 'columns' => [
            ['key' => 'grp_repair', 'name' => '报修', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'frm_repair', 'name' => '报修单', 'node_type' => 'form', 'parent_key' => 'grp_repair'],
        ]];

        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, Blueprint::fromArray($outline), 42);
            $sessions->confirmStage($s, 42);
        }

        $fields = (new FieldNormalizer)->normalize([
            ['key' => 'reporter', 'label' => '报修人', 'type' => 'input_text', 'required' => true],
            ['key' => 'content', 'label' => '报修内容', 'type' => 'textarea', 'required' => true],
            ['key' => 'state', 'label' => '单据状态', 'type' => 'select', 'options' => ['待派单', '维修中', '已完工']],
            ['key' => 'dispatched_at', 'label' => '派单时间', 'type' => 'date_time'],
            ['key' => 'technician', 'label' => '维修师傅', 'type' => 'member_picker'],
            ['key' => 'done_at', 'label' => '完工时间', 'type' => 'date_time'],
            ['key' => 'done_photo', 'label' => '完工照片', 'type' => 'image_upload'],
            ['key' => 'result', 'label' => '维修结果', 'type' => 'textarea'],
            ['key' => 'cost', 'label' => '维修费用', 'type' => 'number'],
        ])['fields'];

        $blueprint = Blueprint::fromArray($outline)->with('forms', ['frm_repair' => FormDocumentFactory::make('报修单', $fields)]);
        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, $blueprint, 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);

        return $s->refresh();
    }
}
