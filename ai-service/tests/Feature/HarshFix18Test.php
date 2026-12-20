<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\ExecutionReport;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\DocRules\DocRules;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ArtifactsService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 真实模型狠测（product/cube-ai-design/聪明化狠测-20261218.md）发现的问题的回归。
 * 夹具 tests/Fixtures/harsh18/ 是开发服会话 40 / 57 当时的真实蓝图和方案（只读导出），会话 42 用已有的 blueprint-561。
 */
class HarshFix18Test extends TestCase
{
    use RefreshDatabase;

    private FakeDeepSeekClient $llm;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([], 404)]);
        config(['ai_models.providers.kimi.api_key' => '', 'ai_models.providers.zhipu.api_key' => '']);
        $this->llm = new FakeDeepSeekClient;
        $this->app->instance(DeepSeekClient::class, $this->llm);
    }

    // =====================================================================
    // M1：做成了却说「没做到」
    // =====================================================================

    /** 会话 57 方案 51：删 6 张表，方案条目说的是简称（「去掉镗刀、拉刀、滚刀、超硬四张检验记录」） */
    public function test_m1_session57_removed_forms_are_recognised_as_done(): void
    {
        $this->assertAllCovered($this->harsh('blueprint-601'), $this->proposal(51));
    }

    /** 会话 40 方案 53：换饼图 + 深色科技 + 饼图挪到最上面（move_widget） */
    public function test_m1_session40_dashboard_move_and_theme_are_recognised_as_done(): void
    {
        $this->assertAllCovered($this->harsh('blueprint-606'), $this->proposal(53));
    }

    /** 会话 42 方案 55：超过一万加老板审批（add_condition_branch，条目里引的是条件字段「所需资金（元）」）+ 签字栏 */
    public function test_m1_session42_condition_branch_is_recognised_as_done(): void
    {
        $data = json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/session42/blueprint-561.json')), true);
        $this->assertAllCovered(Blueprint::fromArray($data), $this->proposal(55));
    }

    /** 不放松：删的是 A，条目说删 B，照样算没做到 */
    public function test_m1_removal_of_another_form_is_still_unmet(): void
    {
        $before = $this->harsh('blueprint-601');
        $after = $this->patcher()->apply($before, [['op' => 'remove_column', 'key' => 'frm_boring_inspection']])['blueprint'];
        $diff = ChangeDiff::between($before, $after, app(PatternCatalog::class));

        $this->assertTrue(ExecutionReport::covered('去掉镗刀检验记录', $diff, $after));
        $this->assertFalse(ExecutionReport::covered('去掉样品流转与留样卡', $diff, $after));
        $this->assertFalse(ExecutionReport::covered('去掉拉刀那张', $diff, $after));
    }

    // =====================================================================
    // M2：对话里改完重新展开，不再悄悄推断生成规则；推断的、自动对齐的不算「这次实际改了」
    // =====================================================================

    /** 会话 42：改报表后重新展开（产物阶段 reexpand），以前会多出 5 条 origin=inferred 的规则 */
    public function test_m2_reexpand_after_a_chat_edit_infers_no_doc_rules(): void
    {
        $published = $this->s42();
        $this->assertTrue((bool) $published->get('data_flows_seeded'));
        // 对话里改完重新展开（reexpand 传 seedDataFlows=true）：已经铺过、有审批 / 打印的蓝图不推断
        $this->assertFalse(ArtifactsService::infersDocRules($published, true));
        $this->assertFalse(ArtifactsService::infersDocRules($published->with('doc_rules_seeded', false), true));
        // 建系统第一次展开：还没铺过、还没有审批和打印
        $fresh = $published->with('data_flows_seeded', false)->with('approval_flows', [])->with('print_templates', []);
        $this->assertTrue(ArtifactsService::infersDocRules($fresh, true));
        $this->assertFalse(ArtifactsService::infersDocRules($fresh, false));
    }

    /** 建系统第一次展开时照旧推断，回复里说清是推断的、怎么不要 */
    public function test_m2_first_build_still_infers_and_says_so(): void
    {
        $bp = $this->s42()->with('doc_rules', [])->with('doc_rules_seeded', false);
        $out = \App\Domain\Generation\DocRules\DocRuleStage::run($bp, true);

        $this->assertNotSame([], $out['doc_rules']);
        $text = implode("\n", $out['doc_rule_notes']);
        $this->assertStringContainsString('是我推断的', $text);
        $this->assertStringContainsString('不用自动生成', $text);
    }

    /** 推断出来的规则加进来、只是自动重新对了对应项：都不列成「这次实际改了」 */
    public function test_m2_inferred_or_realigned_rules_are_not_listed_as_changes(): void
    {
        $before = $this->s42()->with('doc_rules', []);
        $seeded = \App\Domain\Generation\DocRules\DocRuleStage::run($before->with('doc_rules_seeded', false), true);
        $after = $before->with('doc_rules', $seeded['doc_rules']);
        $kinds = array_column(ChangeDiff::between($before, $after)->items, 'kind');
        $this->assertNotContains('doc_rule_added', $kinds);

        // 只是 by=auto 的对应项变了
        $rules = $seeded['doc_rules'];
        $rules[0]['mappings'] = array_slice((array) $rules[0]['mappings'], 1);
        $realigned = $before->with('doc_rules', $rules);
        $this->assertNotContains('doc_rule_changed', array_column(ChangeDiff::between($after, $realigned)->items, 'kind'));

        // 触发方式变了是真改
        $rules[0]['trigger'] = ($rules[0]['trigger'] ?? '') === 'manual' ? 'approved' : 'manual';
        $this->assertContains('doc_rule_changed', array_column(ChangeDiff::between($realigned, $before->with('doc_rules', $rules))->items, 'kind'));
    }

    // =====================================================================
    // K1：「别再问了，直接往下走」「就按这个做吧」= 按推荐往下走（出目录）
    // =====================================================================

    public function test_k1_go_ahead_words_adopt_the_card(): void
    {
        $r = \App\Domain\Generation\Turn\ClarifyReply::read('哎这些我也说不太清，你们按常规的来吧，别再问了，直接往下走');
        $this->assertTrue($r['adopt']);
        $this->assertSame('', $r['rest']);

        $r = \App\Domain\Generation\Turn\ClarifyReply::read('主要就是立项、拆任务派给同事干、记工时、客户验收完收钱。测试我们就记记缺陷。别搞太复杂，就按这个做吧');
        $this->assertTrue($r['adopt']);
        $this->assertStringContainsString('测试我们就记记缺陷', $r['rest']);

        foreach (['继续', '往下走吧', '按常规来', '就这些吧，开始做'] as $said) {
            $this->assertTrue(\App\Domain\Generation\Turn\ClarifyReply::read($said)['adopt'], $said);
        }

        // 不是点头
        foreach (['继续加一张表', '涂层都是外面做的，设备就一个影像仪加硬度计', '客户一般要每批给个检验报告就行'] as $said) {
            $this->assertFalse(\App\Domain\Generation\Turn\ClarifyReply::read($said)['adopt'], $said);
        }
    }

    // =====================================================================
    // K3：「就三样」—— 方案只删了点名的，同组没点到的品类表要问一句；方案卡里不再出现「不会生效」
    // =====================================================================

    public function test_k3_only_these_asks_about_the_leftover_categories(): void
    {
        $before = $this->harsh('blueprint-601');
        $p = $this->proposal(51);
        $after = $this->patcher()->apply($before, $p['ops'])['blueprint'];

        $left = \App\Domain\Generation\Modify\OnlyThese::leftovers($p['said'], $after);
        $this->assertSame(['铰刀检验记录', '可转位刀片检验记录'], $left);
        $this->assertStringContainsString('「铰刀检验记录」「可转位刀片检验记录」没去掉', \App\Domain\Generation\Modify\OnlyThese::line($left));

        // 没说「就…几样」不问；说的不是这一组也不问
        $this->assertSame([], \App\Domain\Generation\Modify\OnlyThese::leftovers('镗刀、拉刀这些我们不做，去掉吧', $after));
        $this->assertSame([], \App\Domain\Generation\Modify\OnlyThese::leftovers('就按这样做吧', $after));
    }

    // =====================================================================
    // M3：回复里没有空值、没有内部编码
    // =====================================================================

    /** 会话 40 方案 52：加排行榜，以前写「（form=frm_node_3，按store_name，数条数，条件 inspection_result eq 不合格）」 */
    public function test_m3_widget_added_is_described_in_plain_words(): void
    {
        $before = $this->harsh('blueprint-549');
        $p = $this->proposal(52);
        $after = $this->patcher()->apply($before, $p['ops'])['blueprint'];
        $diff = ChangeDiff::between($before, $after, app(PatternCatalog::class));
        $report = ExecutionReport::build($before, $after, $diff, $p['said'], $p['plan']['items']);

        $this->assertStringContainsString('取「巡检单」，按「门店名称」分，数条数，只算「巡检结果」是「不合格」的，只显示前 10 个', $report['reply']);
        foreach (['form=', 'store_name', 'inspection_result', ' eq ', '按，', 'frm_node'] as $bad) {
            $this->assertStringNotContainsString($bad, $report['reply']);
        }
        $this->assertSame(1, substr_count($report['reply'], '这次实际改了'));

        // 还没规整的组件（op 里的写法 form / field）也不出空值
        $raw = \App\Domain\Generation\Modify\Ops\DashboardDescriber::plain(null, ['kind' => 'ranking', 'form' => '', 'dimension' => ['field' => ''], 'metric' => ['aggregation' => 'count'], 'filters' => [['field' => '', 'operator' => 'eq', 'value' => '不合格']]]);
        $this->assertSame('（数条数）', $raw);
    }

    // =====================================================================
    // M4 / M6：巡检单不走审批要「自动生成整改单」—— 建草稿规则、照实说，不推新建审批确认单
    // =====================================================================

    public function test_m4_auto_create_from_a_non_approval_form_is_a_draft_rule_and_says_why(): void
    {
        $before = $this->harsh('blueprint-606');
        $r = $this->patcher()->apply($before, [['op' => 'set_doc_rule', 'formKey' => '巡检单', 'to' => '整改单', 'when' => 'approved',
            'only_if' => [['field' => '巡检结果', 'value' => '不合格']]]]);
        $this->assertTrue($r['validation']->passed());
        $rule = DocRules::between($r['blueprint'], 'frm_node_3', 'frm_node_4');
        $this->assertSame('manual', $rule['trigger']);
        $this->assertSame('draft', $rule['submit_mode']);

        $notes = implode("\n", array_map(static fn (array $n): string => (string) ($n['message'] ?? ''), $r['notes']));
        $this->assertStringContainsString('可以一次勾多张', $notes);
        $this->assertStringContainsString('已经发布的单据平台改不了类型', $notes);
        $this->assertStringNotContainsString('可以让巡检单走审批。', $notes);

        $smart = \App\Domain\Generation\Prompt\ModifyPrompt::smartSection();
        $this->assertStringContainsString('不要为了凑「全自动」去新建一张要审批的「确认单」', $smart);
        $this->assertStringContainsString('推荐项仍是不加审批', $smart);
    }

    /** 已发布的系统：普通单据改成要审批的单据照实驳回（平台没有改栏目类型的接口，company-service 核过） */
    public function test_m4_published_form_cannot_become_an_approval_form(): void
    {
        $patcher = new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog, published: true);
        $r = $patcher->apply($this->harsh('blueprint-606'), [['op' => 'convert_to_flow', 'formKey' => 'frm_node_3']]);
        $this->assertFalse($r['validation']->passed());
        $this->assertStringContainsString('不能再从普通单据改成要审批的单据', $r['validation']->errors()[0]->message);
    }

    // =====================================================================
    // M5：没问定时推送，不答「每月自动推送做不到」
    // =====================================================================

    public function test_m5_unasked_push_sentence_is_dropped(): void
    {
        $analysis = '您这句话落在「隐患排查治理」栏目下的隐患登记台账上，要的是一张按整改责任部门看隐患的统计表。这牵动的是数据分析里的一张新统计表。有一点做不到：平台没有「每月自动把表推给您」这种定时推送，表做好后放在「数据分析」栏目里，随时点开就能看，要定期看需要自己进去看。';
        $said = $this->proposal(54)['said'];

        $out = \App\Domain\Generation\Modify\CapabilityGaps::withoutUnaskedPush($analysis, $said);
        $this->assertStringNotContainsString('推送', $out);
        $this->assertStringContainsString('按整改责任部门看隐患的统计表', $out);

        // 客户自己说了「每个月」：照实说做不到的那句留着
        $asked = '有一点要先说清：平台不会每月自动把这张表推给您，得您自己打开看。';
        $this->assertSame($asked, \App\Domain\Generation\Modify\CapabilityGaps::withoutUnaskedPush($asked, '每个月看看各部门花了多少'));
    }

    // ---------- 工具 ----------

    private function s42(): Blueprint
    {
        static $data = null;
        $data ??= json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/session42/blueprint-561.json')), true);

        return Blueprint::fromArray($data);
    }

    private function store42(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $s = $sessions->create(7, 42, '化工安全生产管理', SessionMode::Studio);
        $blueprint = $this->s42();

        foreach ([Stage::Clarify, Stage::Outline, Stage::Fields] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, $blueprint, 42);

            if ($stage !== Stage::Fields) {
                $sessions->confirmStage($s, 42);
            }
        }

        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);

        return $s->refresh();
    }

    private function latest(AiGenSession $s): Blueprint
    {
        return app(BlueprintRepository::class)->latest($s->refresh());
    }

    private function assertAllCovered(Blueprint $before, array $p): void
    {
        $patched = $this->patcher()->apply($before, $p['ops']);
        $after = $patched['blueprint'];
        $diff = ChangeDiff::between($before, $after, app(PatternCatalog::class));
        $this->assertFalse($diff->isEmpty());

        foreach ($p['plan']['items'] as $item) {
            $this->assertTrue(ExecutionReport::covered(trim($item['title'].' '.$item['detail']), $diff, $after), '应算做到了：'.$item['title']."\n".$diff->haystack());
        }

        $report = ExecutionReport::build($before, $after, $diff, $p['said'], $p['plan']['items']);
        $this->assertSame([], array_values(array_filter($report['audit']['unmet'], static fn (string $l): bool => str_contains($l, '没有对应的改动'))), $report['reply']);
        $this->assertStringNotContainsString('没做到的', $report['reply']);
    }

    private function harsh(string $name): Blueprint
    {
        return Blueprint::fromArray(json_decode((string) file_get_contents(base_path('tests/Fixtures/harsh18/'.$name.'.json')), true));
    }

    private function proposal(int $id): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/harsh18/proposal-'.$id.'.json')), true);
    }

    private function patcher(): BlueprintPatcher
    {
        return new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog);
    }
}
