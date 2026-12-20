<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Chat\ChatService;
use App\Domain\Generation\Chat\ProposalService;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ModifyScope;
use App\Domain\Generation\Prompt\ProposalPrompt;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenMessage;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * D4 · 会话 35（开发服，企业 1，「天津xx企业安全管理系统」）：选中「特殊作业许可看板」后说下面这段话，
 * 3 轮全被驳回、只回「AI 试了几次都没做对」。原因：
 *  1. 选中看板时选区只有看板栏目本身，任何操作都判在范围外，because 放行也用不上；
 *  2. 模型如实交了空方案（配色、图表样式做不了）没有出口，一律驳回；
 *  3. 最后一轮的驳回原因没进日志。
 * 外加 D1 / D2 的两处遗留：方案卡不许向客户要编号；有待定方案时问平台能力当提问答。
 */
class Session35DashboardTest extends TestCase
{
    use RefreshDatabase;

    /** 会话 35 客户原话（12-17 17:37 起连发 4 次） */
    private const SAID = '需要有点检的内容，其他的也一样。还有就是驾驶舱，颜色不能只有白色、蓝色、黑色字体。必须多样话的颜色搭配，类似于数据大屏。各个图表也一样，别只有蓝色。还有仪表盘反馈的内容太少，例如：特殊作业许可看板不能只有动火作业的内容。等等你来彻底的分析并改进';

    /** 前端选中看板时发的选区（原样） */
    private const SELECTION = ['ids' => ['frm_cockpit_special_work'], 'kind' => 'column', 'formKey' => null, 'flowCode' => null];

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

    // ---------- 选区：看板 / 聚合页带上取数的表单和报表 ----------

    public function test_dashboard_selection_covers_its_source_forms_same_group_forms_and_reports(): void
    {
        $bp = $this->blueprint();
        $scope = ModifyScope::fromSelection($bp, self::SELECTION);

        $this->assertNotNull($scope);
        $keys = $scope->columnKeys();
        $this->assertContains('frm_cockpit_special_work', $keys);
        $this->assertContains('frm_hot_work_permit', $keys, '看板取数的表单');
        $this->assertContains('frm_confined_space_permit', $keys, '同组的其他许可证（「不能只有动火」要动的正是它们）');
        $this->assertNotContains('frm_daily_check_crane', $keys, '别的分组不算');
        $this->assertStringContainsString('动火作业许可证', $scope->label());

        $this->assertSame(ModifyScope::IN_SCOPE, $scope->judge($bp, ['op' => 'regenerate_data_flow', 'flowCode' => 'hotwork_permit_stats'], 'regenerate_data_flow'));
        $this->assertSame(ModifyScope::IN_SCOPE, $scope->judge($bp, ['op' => 'add_field', 'formKey' => 'frm_confined_space_permit'], 'add_field'));
        $this->assertSame(ModifyScope::IN_SCOPE, $scope->judge($bp, ['op' => 'add_form', 'parentKey' => 'grp_special_work'], 'add_form'));
        $this->assertSame(ModifyScope::OUT_OF_SCOPE, $scope->judge($bp, ['op' => 'add_field', 'formKey' => 'frm_daily_check_crane'], 'add_field'));
    }

    public function test_aggregate_selection_covers_its_report_and_source_form_and_overview_only_its_sources(): void
    {
        $bp = $this->blueprint();
        $agg = ModifyScope::fromSelection($bp, ['kind' => 'column', 'ids' => ['frm_view_hotwork_permit_stats']]);

        $this->assertSame(ModifyScope::IN_SCOPE, $agg->judge($bp, ['op' => 'regenerate_data_flow', 'flowCode' => 'hotwork_permit_stats'], 'regenerate_data_flow'));
        $this->assertSame(ModifyScope::IN_SCOPE, $agg->judge($bp, ['op' => 'add_field', 'formKey' => 'frm_hot_work_permit'], 'add_field'));
        $this->assertSame(ModifyScope::OUT_OF_SCOPE, $agg->judge($bp, ['op' => 'add_field', 'formKey' => 'frm_confined_space_permit'], 'add_field'), '聚合页只管它那一条报表');

        // 总览驾驶舱：只算组件真正取数的表单，不把整个分组都放开
        $overview = ModifyScope::fromSelection($bp, ['kind' => 'column', 'ids' => ['frm_cockpit']]);
        $this->assertContains('frm_daily_check_crane', $overview->columnKeys());
        $this->assertContains('frm_hot_work_permit', $overview->columnKeys());
        $this->assertNotContains('frm_confined_space_permit', $overview->columnKeys());
    }

    /** 会话 35 第 2、3 轮被驳回的那几批操作，现在落得下；点检表不在看板范围，加 because 才放行 */
    public function test_patcher_accepts_the_round_two_ops_of_session_35(): void
    {
        $bp = $this->blueprint();
        $patcher = new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog);

        // 17:42 那一轮：给其他许可证加项（原来 7 条全判越界）
        $out = $patcher->apply($bp, [
            ['op' => 'add_field', 'formKey' => 'frm_confined_space_permit', 'field' => ['key' => 'gas_result', 'label' => '气体检测结果', 'type' => 'input_text']],
        ], self::SELECTION);
        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $out['applied']);

        // 17:37 那一轮：点检表不在这块看板的范围里，没说原因照旧驳回
        $out = $patcher->apply($bp, [
            ['op' => 'add_field', 'formKey' => 'frm_daily_check_crane', 'field' => ['key' => 'item', 'label' => '点检项目', 'type' => 'input_text']],
        ], self::SELECTION);
        $this->assertFalse($out['validation']->passed());

        // 同一批里有落在看板范围里的改动，点检表那条写了 because：放行
        $out = $patcher->apply($bp, [
            ['op' => 'add_field', 'formKey' => 'frm_confined_space_permit', 'field' => ['key' => 'gas_result', 'label' => '气体检测结果', 'type' => 'input_text']],
            ['op' => 'add_field', 'formKey' => 'frm_daily_check_crane', 'field' => ['key' => 'item', 'label' => '点检项目', 'type' => 'input_text'], 'because' => '客户要求看板里有点检的内容，先让点检表记下点检项目'],
        ], self::SELECTION);
        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $this->assertSame(2, $out['applied']);
    }

    // ---------- 整轮：原话 + 选区走 ChatService ----------

    /** 模型照实说「一处都改不了」：当一次回答，不出方案、不失败、会话状态不变，配色做不到说清并给替代 */
    public function test_nothing_doable_becomes_a_plain_answer_instead_of_a_failure(): void
    {
        $s = $this->s35();
        $before = $s->status;
        $this->llm->respondWith(function (array $messages): array {
            $system = (string) ($messages[0]['content'] ?? '');

            if (str_contains($system, '意图分类器')) {
                return ['thinking' => '大调整', 'intent' => 'proposal_needed', 'confidence' => 0.9, 'reason' => '同时涉及点检内容、多个驾驶舱和图表配色'];
            }

            $this->assertStringContainsString('nothing_doable', $system, '提示词里要有这条出口');
            $user = (string) ($messages[1]['content'] ?? '');
            $this->assertStringContainsString('动火作业许可证', $user, '选中看板时要告诉模型它从哪些表单取数');

            return ['nothing_doable' => true, 'analysis' => '看板的颜色和图表样式是平台统一的，在对话里改不了。', 'plan' => ['summary' => '', 'items' => []], 'ops' => []];
        });

        $out = app(ChatService::class)->chat($s, self::SAID, self::SELECTION, 42);

        $this->assertSame('question', $out['kind'], (string) $out['reply']);
        $this->assertSame('cannot', $out['status_hint']);
        $this->assertNull($out['proposal']);
        $this->assertSame(0, AiGenProposal::query()->where('session_id', $s->id)->count());
        $this->assertStringContainsString('对话里改不了', $out['reply']);
        $this->assertStringContainsString('「AI 问数」', $out['reply'], '配色做不到要给替代办法');
        $this->assertStringContainsString('没有任何改动', $out['reply']);
        $this->assertSame($out['reply'], AiGenMessage::query()->where('session_id', $s->id)->where('role', 'system')->latest('id')->value('content'));
        $this->assertSame($before, $s->refresh()->status);
    }

    /** 选中看板、第一轮交空方案被驳回，第二轮给同组许可证加项：不再判越界，出方案卡，卡上说清配色做不到 */
    public function test_session_35_now_gets_a_proposal_for_the_permit_forms(): void
    {
        $s = $this->s35();
        $round = 0;
        $this->llm->respondWith(function (array $messages) use (&$round): array {
            $system = (string) ($messages[0]['content'] ?? '');

            if (str_contains($system, '意图分类器')) {
                return ['thinking' => '大调整', 'intent' => 'proposal_needed', 'confidence' => 0.9, 'reason' => '多个看板'];
            }

            $round++;

            if ($round === 1) {
                return ['analysis' => '配色改不了。', 'plan' => ['summary' => '', 'items' => []], 'ops' => []];
            }

            return [
                'analysis' => '特殊作业许可看板现在只从动火作业取数，我给受限空间作业也补上作业结果，后面的报表就能统计到。配色这块对话里改不了。',
                'assumptions' => [],
                'questions' => [],
                'plan' => ['summary' => '补齐特殊作业', 'items' => [['title' => '受限空间作业记下气体检测结果', 'detail' => '作业前要测气体，结果记下来']]],
                'ops' => [['op' => 'add_field', 'formKey' => 'frm_confined_space_permit', 'field' => ['key' => 'gas_result', 'label' => '气体检测结果', 'type' => 'input_text']]],
            ];
        });

        $out = app(ChatService::class)->chat($s, self::SAID, self::SELECTION, 42);

        $this->assertSame('proposal', $out['kind'], (string) $out['reply']);
        $this->assertInstanceOf(AiGenProposal::class, $out['proposal']);
        $this->assertStringContainsString('「AI 问数」', $out['reply'], '配色做不到写进卡上的「做不到」');
        $this->assertSame(2, $round);
    }

    /** 其他空输出照旧驳回；最后一轮的原因也进日志（ai.generation.gave_up） */
    public function test_empty_output_without_the_flag_is_still_rejected_and_the_last_round_is_logged(): void
    {
        $s = $this->s35();
        Log::spy();
        $this->llm->respondWith(static function (array $messages): array {
            if (str_contains((string) ($messages[0]['content'] ?? ''), '意图分类器')) {
                return ['thinking' => '大调整', 'intent' => 'proposal_needed', 'confidence' => 0.9, 'reason' => '多个看板'];
            }

            return ['analysis' => '我想想。', 'plan' => ['summary' => '', 'items' => []], 'ops' => []];
        });

        try {
            app(ChatService::class)->chat($s, '特殊作业许可看板 再完善一下', self::SELECTION, 42);
            $this->fail('空方案不该被接受');
        } catch (GenerationFailedException) {
            // 照旧由回合收尾
        }

        Log::shouldHaveReceived('info')->withArgs(static fn (string $event, array $ctx = []): bool => $event === 'ai.generation.gave_up'
            && $ctx['session_id'] === $s->id
            && in_array('proposal.ops_empty', array_column($ctx['errors'], 'code'), true));
    }

    // ---------- D1 / D2 遗留 ----------

    /** 方案卡也不许向客户要编号（D1 遗留：FieldLocator::scrubReply 接进方案流） */
    public function test_proposal_card_never_asks_the_customer_for_an_id(): void
    {
        $s = $this->s35();
        $this->llm->respondWith(static function (array $messages): array {
            if (str_contains((string) ($messages[0]['content'] ?? ''), '意图分类器')) {
                return ['thinking' => '加项', 'intent' => 'proposal_needed', 'confidence' => 0.9, 'reason' => '加项'];
            }

            return [
                'analysis' => '要在 frm_confined_space_permit 里加气体检测结果。请告诉我检测人那一项的字段编号，我好接上。',
                'assumptions' => [],
                'questions' => [],
                'plan' => ['summary' => '加气体检测', 'items' => [['title' => '受限空间作业记下气体检测结果', 'detail' => '作业前测气体']]],
                'ops' => [['op' => 'add_field', 'formKey' => 'frm_confined_space_permit', 'field' => ['key' => 'gas_result', 'label' => '气体检测结果', 'type' => 'input_text']]],
            ];
        });

        $out = app(ChatService::class)->chat($s, '受限空间作业要记气体检测结果 检测人也要', [], 42);

        $this->assertSame('proposal', $out['kind'], (string) $out['reply']);
        $this->assertStringNotContainsString('编号', $out['reply']);
        $this->assertStringNotContainsString('frm_confined_space_permit', $out['reply']);
        $this->assertStringContainsString('受限空间作业许可证', $out['reply']);
    }

    /** 方案提示词：排名 / 统计用 rank_count / rank_amount；做不了时的出口（D1 遗留 + 会话 35） */
    public function test_proposal_prompt_mentions_ranking_layouts_and_the_nothing_doable_exit(): void
    {
        $system = (new ProposalPrompt)->system([]);

        $this->assertStringContainsString('rank_count', $system);
        $this->assertStringContainsString('rank_amount', $system);
        $this->assertStringContainsString('"nothing_doable": true', $system);
        $this->assertStringContainsString('配色', $system);
        $this->assertTrue(ProposalService::asksForStyling(self::SAID));
        $this->assertFalse(ProposalService::asksForStyling('受限空间作业要记气体检测结果'));
    }

    /** 桌上有待定方案时问平台能力：当提问答，方案原样留着，不当成对方案的意见（D2 遗留） */
    public function test_capability_question_with_a_pending_proposal_is_answered_and_the_card_stays(): void
    {
        $s = $this->s35();
        $proposal = AiGenProposal::query()->create([
            'session_id' => $s->id,
            'version' => 1,
            'status' => AiGenProposal::STATUS_PENDING,
            'instruction' => '受限空间作业要记气体检测结果',
            'analysis_json' => ['analysis' => '给受限空间作业加气体检测结果。'],
            'plan_json' => ['summary' => '加气体检测', 'items' => [['title' => '加气体检测结果', 'detail' => '']]],
            'ops_json' => [['op' => 'add_field', 'formKey' => 'frm_confined_space_permit', 'field' => ['key' => 'gas_result', 'label' => '气体检测结果', 'type' => 'input_text']]],
            'questions_json' => [],
            'created_by' => 42,
        ]);
        $this->llm->respondWith(static fn (array $messages): array => ['reply' => '短信只能发验证码，提醒可以在「消息推送设置」里配。']);

        $out = app(ChatService::class)->chat($s, '作业票快到期了能不能给我发个短信提醒？', [], 42);

        $this->assertSame('question', $out['kind'], (string) $out['reply']);
        $this->assertNull($out['proposal']);
        $this->assertSame(AiGenProposal::STATUS_PENDING, $proposal->refresh()->status, '方案还在桌上');
        $this->assertSame(1, AiGenProposal::query()->where('session_id', $s->id)->count(), '没有出新一版方案');
        $this->assertCount(1, $this->llm->calls, '只答一次');
        $this->assertStringNotContainsString('给我出一份方案', (string) $this->llm->calls[0]['messages'][0]['content']);
    }

    // ---------------------------------------------------------------------

    private function blueprint(): Blueprint
    {
        $norm = static fn (array $f): array => (new FieldNormalizer)->normalize($f)['fields'];
        $permit = $norm([
            ['key' => 'apply_date', 'label' => '申请日期', 'type' => 'date_time'],
            ['key' => 'place', 'label' => '作业地点', 'type' => 'input_text'],
            ['key' => 'level', 'label' => '作业级别', 'type' => 'select', 'options' => ['一级', '二级', '特级']],
        ]);
        $check = $norm([
            ['key' => 'check_date', 'label' => '点检日期', 'type' => 'date_time'],
            ['key' => 'device', 'label' => '设备', 'type' => 'input_text'],
        ]);

        return Blueprint::fromArray([
            'app' => ['name' => '天津xx企业安全管理系统'],
            'modules' => [['key' => 'special_work', 'name' => '特殊作业']],
            'columns' => [
                ['key' => 'grp_cockpit', 'name' => '驾驶舱', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_cockpit', 'name' => '天津xx企业安全驾驶舱', 'node_type' => 'dashboard', 'parent_key' => 'grp_cockpit'],
                ['key' => 'frm_cockpit_special_work', 'name' => '特殊作业许可看板', 'node_type' => 'dashboard', 'parent_key' => 'grp_cockpit'],
                ['key' => 'grp_analytics', 'name' => '统计分析', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_view_hotwork_permit_stats', 'name' => '动火作业票统计', 'node_type' => 'aggregate', 'parent_key' => 'grp_analytics'],
                ['key' => 'grp_special_work', 'name' => '特殊作业管理', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_hot_work_permit', 'name' => '动火作业许可证', 'node_type' => 'form', 'parent_key' => 'grp_special_work', 'module' => 'special_work'],
                ['key' => 'frm_confined_space_permit', 'name' => '受限空间作业许可证', 'node_type' => 'form', 'parent_key' => 'grp_special_work'],
                ['key' => 'grp_equipment_maintenance', 'name' => '设备设施与检维修', 'node_type' => 'group', 'parent_key' => null],
                ['key' => 'frm_daily_check_crane', 'name' => '起重机械日检记录', 'node_type' => 'form', 'parent_key' => 'grp_equipment_maintenance'],
            ],
            'forms' => [
                'frm_hot_work_permit' => FormDocumentFactory::make('动火作业许可证', $permit),
                'frm_confined_space_permit' => FormDocumentFactory::make('受限空间作业许可证', $permit),
                'frm_daily_check_crane' => FormDocumentFactory::make('起重机械日检记录', $check),
            ],
            'data_flows' => [
                ['pattern_code' => 'hotwork_permit_stats', '__columnKey' => 'frm_hot_work_permit', 'form_name' => '动火作业许可证', 'name' => '动火作业票统计', 'kind' => 'stats', 'params' => [], 'slots' => [], 'data' => ['nodes' => [], 'edges' => []]],
            ],
            'dashboards' => [
                ['__columnKey' => 'frm_cockpit', 'name' => '天津xx企业安全驾驶舱', 'widgets' => [
                    ['kind' => 'metric', 'title' => '动火作业许可证总数', 'column_key' => 'frm_hot_work_permit'],
                    ['kind' => 'table', 'title' => '起重机械日检明细', 'column_key' => 'frm_daily_check_crane'],
                ]],
                ['__columnKey' => 'frm_cockpit_special_work', 'name' => '特殊作业许可看板', 'widgets' => [
                    ['kind' => 'metric', 'title' => '动火作业许可证总数', 'column_key' => 'frm_hot_work_permit'],
                    ['kind' => 'bar', 'title' => '动火作业按作业级别分布', 'column_key' => 'frm_hot_work_permit'],
                ]],
            ],
            'aggregate_pages' => [
                ['__columnKey' => 'frm_view_hotwork_permit_stats', 'name' => '动火作业票统计', 'pattern_code' => 'hotwork_permit_stats', 'fields' => []],
            ],
        ]);
    }

    private function s35(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $s = $sessions->create(1, 42, '天津xx企业安全管理系统', SessionMode::Studio);
        $bp = $this->blueprint();
        $outline = Blueprint::fromArray(['app' => $bp->toArray()['app'], 'modules' => $bp->toArray()['modules'], 'columns' => $bp->columns()]);

        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, $outline, 42);
            $sessions->confirmStage($s, 42);
        }

        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, $bp, 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);
        $this->assertNotNull(app(BlueprintRepository::class)->latest($s->refresh())->findColumn('frm_cockpit_special_work'));

        return $s->refresh();
    }
}
