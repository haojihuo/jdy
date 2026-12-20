<?php

namespace Tests\Feature;

use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Artifacts\RankingDataFlows;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\FieldLocator;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 狠测报告（product/cube-ai-design/狠测报告-20261217.md）问题 1、问题 5（转流程单、拆表、加排名报表）。
 * 输入用报告里客户的原话，模型用假的，照报告里的样子出错，守住的是程序这一侧：
 *  - 简称、近义说法也能给出带编号的候选，模型不用自己编编号；绝不向客户要编号；
 *  - 一批里有先后依赖的操作，在中间蓝图上按依赖落地，不因「还没有审批流」整批驳回；
 *  - 编出来的报表版式纠正到合法的通用排名版式，纠不了的给出准确的可选值。
 */
class FindFieldAndBatchOrderTest extends TestCase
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

    // =====================================================================
    // 问题 1：简称、近义说法找不到表单 / 字段
    // =====================================================================

    /** M2：「派单那张 师傅那个」→「派单与完工」里的「维修师傅」（编码 technician） */
    public function test_m2_short_names_point_to_dispatch_form_and_technician(): void
    {
        $bp = $this->repairBlueprint();
        $said = '派单那张 师傅那个别是死的名字…改成能直接选我们公司的人';

        $this->assertSame('frm_dispatch', array_key_first(FieldLocator::formScores($bp, $said)));
        $top = FieldLocator::candidates($bp, $said)[0];
        $this->assertSame(['frm_dispatch', '维修师傅', 'technician'], [$top['formKey'], $top['label'], $top['code']]);
    }

    /** R1（会话 33）：「店名」→「门店名称」；「巡检那个」→「巡检记录」 */
    public function test_r1_store_name_short_form(): void
    {
        $bp = $this->storeBlueprint();
        $said = '巡检那个店名让人选吧';

        $this->assertSame('frm_insp', array_key_first(FieldLocator::formScores($bp, $said)));
        $top = FieldLocator::candidates($bp, $said)[0];
        $this->assertSame(['frm_insp', '门店名称'], [$top['formKey'], $top['label']]);
    }

    /** M6b：「那就先手填吧」什么名字都没有，接上上一轮对话里说的「总费用」 */
    public function test_m6b_bare_reply_uses_recent_conversation(): void
    {
        $bp = $this->repairBlueprint();
        $recent = "用户：派单与完工里加个总费用\nAI：「派单与完工」加了「总费用」，现在是只读的。";
        $top = FieldLocator::candidates($bp, '那就先手填吧', $recent)[0];

        $this->assertSame(['frm_dispatch', '总费用'], [$top['formKey'], $top['label']]);
    }

    /** 提示词里：最可能指的那几处带 fieldId；三张表全对不上时也给全量带编号的清单，不再只有名字 */
    public function test_prompt_always_carries_field_ids(): void
    {
        $s = $this->repairSession();
        $technician = $this->fid($s, 'frm_dispatch', '维修师傅');
        $this->llm->pushJson(['reply' => '要改哪一项？', 'needs_clarification' => true, 'ops' => []]);
        app(ModifyService::class)->modify($s, '派单那张 师傅那个别是死的名字…改成能直接选我们公司的人', [], 42);

        $prompt = $this->prompt(0);
        $this->assertStringContainsString('【用户这句话最可能指的是】', $prompt);
        $this->assertMatchesRegularExpression('/「派单与完工」里的「维修师傅」（formKey=frm_dispatch，fieldId='.preg_quote($technician, '/').'，code=technician/u', $prompt);
        $this->assertStringContainsString('绝不向客户要「编号', $prompt);

        // 新会话里一句话什么名字都没有：三张表的字段也都带编号给出
        $this->llm->pushJson(['reply' => '好的', 'needs_clarification' => true, 'ops' => []]);
        app(ModifyService::class)->modify($this->repairSession(), '嗯 就这样弄吧', [], 42);
        $prompt = $this->prompt(1);
        $this->assertStringContainsString($technician.' | code=technician | 维修师傅', $prompt);
        $this->assertStringContainsString('表单「回访记录」', $prompt);
        $this->assertStringNotContainsString('先反问是不是改这张表', $prompt);
    }

    /** M6b：AI 回「拿不到它的填写项编号…或者告诉我它的编号」→ 换成业务名称的候选让客户点选 */
    public function test_m6b_reply_asking_for_id_becomes_a_pick_list(): void
    {
        $s = $this->repairSession();
        $this->llm->pushJson(['reply' => '「总费用」这一栏我这边拿不到它的填写项编号，没法直接改。您可以在右边点一下它，或者告诉我它的编号。', 'needs_clarification' => true, 'ops' => []]);

        $r = app(ModifyService::class)->modify($s, '那就先手填吧', [], 42);

        $this->assertStringNotContainsString('编号', $r['reply']);
        $this->assertStringContainsString('「派单与完工」里的「总费用」', $r['reply']);
        $this->assertStringContainsString('回个数字或名字就行', $r['reply']);
    }

    /** 模型什么都没说就反问：按简称找出的候选让客户点选，而不是「这句话我还没对上」 */
    public function test_silent_question_offers_fuzzy_candidates(): void
    {
        $s = $this->repairSession();
        $this->llm->pushJson(['reply' => '', 'needs_clarification' => true, 'ops' => []]);

        $r = app(ModifyService::class)->modify($s, '派单那张 师傅那个别是死的名字', [], 42);

        $this->assertStringContainsString('1. 「派单与完工」里的「维修师傅」', $r['reply']);
        $this->assertStringNotContainsString('编号', $r['reply']);
    }

    public function test_reply_guard_detects_id_requests_and_humanizes_codes(): void
    {
        $bp = $this->repairBlueprint();

        foreach (['或者告诉我它的编号', '麻烦提供一下字段ID', '它的 fieldId 是多少？', '我这边拿不到填写项编号'] as $ask) {
            $this->assertTrue(FieldLocator::asksForId($ask), $ask);
        }
        $this->assertFalse(FieldLocator::asksForId('「派单单号」改成自动编号了。'));

        // 字段 code 唯一，换成名字；fld_2 在三张表里都有，指不准就不换
        $this->assertSame('已把「维修师傅」改成选人，「派单与完工」里别的没动。', FieldLocator::humanize('已把technician改成选人，frm_dispatch里别的没动。', $bp));
        $this->assertSame('fld_2 改好了', FieldLocator::humanize('fld_2 改好了', $bp));
    }

    /** M3c：驳回原因列出这张表现有的人员字段（technician「维修师傅」），不再叫模型「先加一个 member_picker」 */
    public function test_m3c_unknown_member_field_hint_lists_existing_member_fields(): void
    {
        $bp = $this->repairBlueprint();
        $bp = $this->patcher()->apply($bp, [['op' => 'convert_to_flow', 'formKey' => 'frm_dispatch', 'patternCode' => 'single_approver']])['blueprint'];

        $out = $this->patcher()->apply($bp, [['op' => 'update_node_approver', 'formKey' => 'frm_dispatch', 'nodeId' => 'appr_1',
            'approver' => ['mode' => 'memberField', 'memberFieldCode' => 'repair_worker']]]);

        $issue = $out['validation']->errors()[0];
        $this->assertStringContainsString('repair_worker', $issue->message);
        $this->assertStringContainsString('code=technician）「维修师傅」', (string) $issue->hint);
        $this->assertStringNotContainsString('先用 add_field', (string) $issue->hint);

        // 写成字段名「维修师傅」（一字不差）照样认
        $ok = $this->patcher()->apply($bp, [['op' => 'update_node_approver', 'formKey' => 'frm_dispatch', 'nodeId' => 'appr_1',
            'approver' => ['mode' => 'memberField', 'memberFieldCode' => '维修师傅']]]);
        $this->assertTrue($ok['validation']->passed());
    }

    /** update_field 写成字段 code 或字段名（一字不差）也能落地；编出来的编号被驳回时附上现有字段清单 */
    public function test_field_refs_by_code_or_label_resolve_and_bad_ids_get_the_list(): void
    {
        $bp = $this->repairBlueprint();

        $ok = $this->patcher()->apply($bp, [
            ['op' => 'update_field', 'formKey' => 'frm_dispatch', 'fieldId' => 'total_cost', 'set' => ['readonly' => false]],
            ['op' => 'update_field', 'formKey' => '派单与完工', 'fieldId' => '维修师傅', 'set' => ['required' => true]],
        ]);
        $this->assertTrue($ok['validation']->passed());
        $fields = collect($ok['blueprint']->fields('frm_dispatch'))->keyBy('label');
        $this->assertFalse((bool) $fields['总费用']['readonly']);
        $this->assertTrue((bool) $fields['维修师傅']['required']);

        $bad = $this->patcher()->apply($bp, [['op' => 'update_field', 'formKey' => 'frm_dispatch', 'fieldId' => 'fld_dispatch_worker', 'set' => ['required' => true]]]);
        $this->assertStringContainsString('「维修师傅」', (string) $bad['validation']->errors()[0]->hint);
    }

    // =====================================================================
    // 问题 5：一批里有先后依赖
    // =====================================================================

    /** M3a：「单子派给哪个师傅就跑到哪个师傅那」= 先转流程单，再把审批人指到「维修师傅」。模型还把顺序写反了 */
    public function test_m3a_convert_then_set_approver_in_one_batch_even_out_of_order(): void
    {
        $s = $this->repairSession();
        $this->llm->pushJson(['reply' => '派单与完工改成要处理的单据，派给哪个师傅就由哪个师傅处理。', 'needs_clarification' => false, 'ops' => [
            ['op' => 'update_node_approver', 'formKey' => 'frm_dispatch', 'nodeId' => 'appr_1', 'approver' => ['mode' => 'memberField', 'memberFieldCode' => 'technician']],
            ['op' => 'rename_node', 'formKey' => 'frm_dispatch', 'nodeId' => 'appr_1', 'name' => '维修师傅处理'],
            ['op' => 'convert_to_flow', 'formKey' => 'frm_dispatch', 'patternCode' => 'single_approver'],
        ]]);

        $r = app(ModifyService::class)->modify($s, '那就按你说的那个弄，单子派给哪个师傅就跑到哪个师傅那', [], 42);

        $this->assertCount(1, $this->llm->calls, '一次就落地，不再被「还没有审批流」驳回');
        $this->assertNotNull($r['record']);
        $bp = $this->latest($s);
        $this->assertSame('flow_form', $bp->findColumn('frm_dispatch')['node_type']);
        $flow = collect($bp->approvalFlows())->firstWhere('__columnKey', 'frm_dispatch');
        $this->assertTrue($flow['__frozen'] ?? false);
        $node = $flow['flow']['nodes'][0];
        $this->assertSame(['维修师傅处理', 'memberField', '维修师傅'], [$node['name'], $node['approver']['mode'], $node['approver']['memberFieldLabel']]);
    }

    /** 已是流程单、刚 set_pattern 换了骨架：同一批里接着插步骤，在展开出来的节点上做 */
    public function test_set_pattern_then_insert_node_in_one_batch(): void
    {
        $bp = $this->patcher()->apply($this->repairBlueprint(), [['op' => 'convert_to_flow', 'formKey' => 'frm_dispatch']])['blueprint'];

        $out = $this->patcher()->apply($bp, [
            ['op' => 'set_pattern', 'formKey' => 'frm_dispatch', 'patternCode' => 'single_approver'],
            ['op' => 'insert_node', 'formKey' => 'frm_dispatch', 'afterNodeId' => 'appr_1', 'name' => '师傅完工确认',
                'approver' => ['mode' => 'memberField', 'memberFieldCode' => 'technician']],
            ['op' => 'set_node_fields', 'formKey' => 'frm_dispatch', 'nodeId' => 'appr_2', 'fields' => [['fieldId' => 'finish_time', 'visibility' => 'editable']]],
        ]);

        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->errors(), JSON_UNESCAPED_UNICODE));
        $nodes = collect($out['blueprint']->approvalFlows())->firstWhere('__columnKey', 'frm_dispatch')['flow']['nodes'];
        $this->assertSame('师傅完工确认', $nodes[1]['name']);
        $this->assertSame('完工时间', $nodes[1]['fields'][0]['label']);
    }

    /** 先往表里加字段、后建表（顺序写反）：建表那条落地后，加字段那条在中间蓝图上重试成功 */
    public function test_add_field_before_add_form_is_retried_after_the_form_exists(): void
    {
        $out = $this->patcher()->apply($this->repairBlueprint(), [
            ['op' => 'add_field', 'formKey' => 'frm_material', 'field' => ['key' => 'mat', 'label' => '材料名称', 'type' => 'input_text']],
            ['op' => 'add_form', 'key' => 'frm_material', 'name' => '材料台账', 'nodeType' => 'form', 'parentKey' => 'grp_repair', 'purpose' => '记材料'],
        ]);

        $this->assertTrue($out['validation']->passed());
        $this->assertStringContainsString('材料名称', (string) $out['blueprint']->findColumn('frm_material')['purpose']);
        $this->assertSame(2, $out['applied']);
    }

    /** M7：「派单与完工这张单子太长了，拆开吧」= 建「完工」+ 挪字段 + 在新单上配审批。新单还没字段，审批记进用途、照实说 */
    public function test_m7_split_form_does_not_fail_on_missing_flow_of_the_new_form(): void
    {
        $bp = $this->repairBlueprint();
        $finish = (string) collect($bp->fields('frm_dispatch'))->firstWhere('label', '完工时间')['id'];

        $out = $this->patcher()->apply($bp, [
            ['op' => 'add_form', 'key' => 'frm_finish', 'name' => '完工', 'nodeType' => 'flow_form', 'parentKey' => 'grp_repair', 'purpose' => '师傅完工后填'],
            ['op' => 'add_field', 'formKey' => 'frm_finish', 'field' => ['key' => 'finish_time', 'label' => '完工时间', 'type' => 'date_time']],
            ['op' => 'add_field', 'formKey' => 'frm_finish', 'field' => ['key' => 'dispatch', 'label' => '关联派单', 'type' => 'select_data', 'relation' => ['targetFormKey' => 'frm_dispatch', 'displayFields' => ['派单单号']]]],
            ['op' => 'remove_field', 'formKey' => 'frm_dispatch', 'fieldId' => $finish],
            ['op' => 'insert_node', 'formKey' => 'frm_finish', 'name' => '师傅完工确认', 'approver' => ['mode' => 'memberField', 'memberFieldCode' => 'technician']],
            ['op' => 'set_node_fields', 'formKey' => 'frm_finish', 'nodeId' => 'appr_1', 'fields' => [['fieldId' => 'finish_time', 'visibility' => 'editable']]],
        ]);

        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->errors(), JSON_UNESCAPED_UNICODE));
        $purpose = (string) $out['blueprint']->findColumn('frm_finish')['purpose'];
        $this->assertStringContainsString('完工时间', $purpose);
        $this->assertStringContainsString('审批要求：加一步「师傅完工确认」', $purpose);
        $this->assertNull(collect($out['blueprint']->fields('frm_dispatch'))->firstWhere('label', '完工时间'));
        $this->assertContains('modify.flow_deferred', array_column($out['notes'], 'code'));
    }

    /** 真的缺前提（普通单据、这一批也没转流程单）：照旧驳回，提示里写清楚同一批先 set_pattern / convert_to_flow */
    public function test_node_op_on_plain_form_without_conversion_is_still_rejected(): void
    {
        $out = $this->patcher()->apply($this->repairBlueprint(), [
            ['op' => 'insert_node', 'formKey' => 'frm_dispatch', 'name' => '师傅处理', 'approver' => ['mode' => 'initiator']],
        ]);

        $this->assertFalse($out['validation']->passed());
        $this->assertSame(0, $out['applied']);
    }

    // =====================================================================
    // 问题 5：加排名 / 统计报表
    // =====================================================================

    /** B3：「每个小区的排名，哪个小区报修最多 修得最慢」，模型编了 repair_rank_by_community → 纠正成通用排名版式 */
    public function test_b3_invented_rank_code_is_corrected_to_ranking_flow(): void
    {
        $bp = $this->repairBlueprint();

        $out = $this->patcher()->apply($bp, [
            ['op' => 'regenerate_data_flow', 'flowCode' => 'repair_rank_by_community', 'formKey' => 'frm_repair', 'name' => '各小区报修排名（报修最多、修得最慢）',
                'params' => ['slotFieldKeys' => ['community' => 'community']]],
        ]);

        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->errors(), JSON_UNESCAPED_UNICODE));
        $flow = $out['blueprint']->dataFlows()[0];
        $this->assertStringStartsWith('rank_amount__', $flow['pattern_code'], '「修得最慢」带上维修时长');
        $this->assertSame(['community', 'repair_hours'], [$flow['slots']['category']['code'], $flow['slots']['amount']['code']]);
        $agg = collect($flow['data']['nodes'])->firstWhere('type', 'aggregate')['config'];
        $this->assertSame('小区', $agg['groupFields'][0]['fieldCode']);
        $this->assertSame(['单数', '维修时长合计', '维修时长平均'], array_column($agg['metrics'], 'aliasName'));
        $this->assertTrue(DataFlowBuilder::validate($flow['data'], $flow['name'])->passed());
        $this->assertContains('modify.data_flow_corrected', array_column($out['notes'], 'code'));

        // 产物阶段重新展开：同一个 code 在通用目录里找得到，按存下来的参数展开出同一张图
        $definition = (new DataFlowCatalog)->get($flow['pattern_code']);
        $this->assertNotNull($definition);
        $again = (new DataFlowBuilder)->build($definition, $flow['params'], $bp->fields('frm_repair'), 'frm_repair', '报修单');
        $this->assertSame($flow['data'], $again['data']);
    }

    /** 会话 33 R3/R4：「老板说要能看到每个店的排名」→ rank_count，按「门店名称」分组；再加一张不覆盖前一张 */
    public function test_r3_store_ranking_and_second_ranking_does_not_overwrite(): void
    {
        $bp = $this->storeBlueprint();

        $out = $this->patcher()->apply($bp, [
            ['op' => 'regenerate_data_flow', 'flowCode' => 'rank_count', 'formKey' => 'frm_insp', 'name' => '各门店巡检问题排名', 'params' => ['slotFieldKeys' => ['category' => '门店名称']]],
            ['op' => 'regenerate_data_flow', 'flowCode' => 'store_rank', 'formKey' => '巡检记录', 'name' => '按督导统计巡检次数', 'params' => ['slotFieldKeys' => ['category' => 'sup']]],
        ]);

        $this->assertTrue($out['validation']->passed(), json_encode($out['validation']->errors(), JSON_UNESCAPED_UNICODE));
        $flows = $out['blueprint']->dataFlows();
        $this->assertCount(2, $flows);
        $this->assertSame(['门店名称', '督导'], [$flows[0]['slots']['category']['label'], $flows[1]['slots']['category']['label']]);
        $this->assertNotSame($flows[0]['pattern_code'], $flows[1]['pattern_code']);
    }

    /** 和合法 code 只差一点（拼错）：纠正到最像的；完全不像又不是排名：驳回，hint 里给出准确的可选值 */
    public function test_unknown_flow_code_corrected_or_rejected_with_exact_choices(): void
    {
        $bp = $this->storeBlueprint();
        $catalog = (new DataFlowCatalog)->withExpertFlows(['insp_problem_by_type' => [
            'code' => 'insp_problem_by_type', 'name' => '问题类型分布', 'kind' => 'report', 'priority' => 10,
            'source' => ['form_key' => 'frm_insp', 'form_name' => '巡检记录', 'slots' => ['no' => ['code' => 'store', 'label' => '门店名称', 'type' => 'string']]],
            'steps' => [
                ['type' => 'clean', 'keep' => [['slot' => 'no', 'as' => '门店']], 'formulas' => []],
                ['type' => 'aggregate', 'group' => [['column' => '门店', 'type' => 'string']], 'metrics' => [['func' => 'count', 'column' => '门店', 'as' => '次数']]],
            ],
            'output' => ['dataset_name' => '问题类型分布'],
        ]]);
        $patcher = new BlueprintPatcher(app(PatternCatalog::class), $catalog);

        $fixed = $patcher->apply($bp, [['op' => 'regenerate_data_flow', 'flowCode' => 'insp_problems_by_type']]);
        $this->assertTrue($fixed['validation']->passed());
        $this->assertSame('insp_problem_by_type', $fixed['blueprint']->dataFlows()[0]['pattern_code']);

        $bad = $patcher->apply($bp, [['op' => 'regenerate_data_flow', 'flowCode' => 'zzz_weird', 'name' => '巡检汇总']]);
        $this->assertFalse($bad['validation']->passed());
        $hint = (string) $bad['validation']->errors()[0]->hint;
        $this->assertStringContainsString('insp_problem_by_type', $hint);
        $this->assertStringContainsString('rank_count', $hint);
        $this->assertStringContainsString('rank_amount', $hint);
    }

    /** 通用模式（没挂专家）也能加：对话里看到的版式菜单带上排名版式，B3 走完整个修改流程，报表真的加上 */
    public function test_b3_end_to_end_through_modify_service(): void
    {
        $s = $this->repairSession();
        $this->llm->pushJson(['reply' => '加了各小区报修排名。', 'needs_clarification' => false, 'ops' => [
            ['op' => 'regenerate_data_flow', 'flowCode' => 'repair_rank_by_community', 'name' => '各小区报修排名'],
        ]])->pushJson(['reply' => '加了各小区报修排名。', 'needs_clarification' => false, 'ops' => [
            ['op' => 'regenerate_data_flow', 'flowCode' => 'rank_count', 'formKey' => 'frm_repair', 'name' => '各小区报修排名', 'params' => ['slotFieldKeys' => ['category' => 'community']]],
        ]]);

        $r = app(ModifyService::class)->modify($s, '老板说要能看到每个小区的排名，哪个小区报修最多', [], 42);

        $this->assertStringContainsString('rank_count', $this->prompt(0));
        $this->assertNotNull($r['record']);
        $flows = $this->latest($s)->dataFlows();
        $this->assertCount(1, $flows);
        $this->assertTrue(RankingDataFlows::isRanking($flows[0]['pattern_code']));
        $this->assertSame('小区', $flows[0]['slots']['category']['label']);
        $this->assertStringContainsString('各小区报修排名', $r['reply']);
    }

    // =====================================================================
    // 夹具：物业报修（会话 36 的样子）、门店巡检（会话 33）
    // =====================================================================

    private function repairBlueprint(): Blueprint
    {
        $norm = static fn (array $f): array => (new FieldNormalizer)->normalize($f)['fields'];
        $columns = [
            ['key' => 'grp_repair', 'name' => '物业报修', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'frm_repair', 'name' => '报修单', 'node_type' => 'form', 'parent_key' => 'grp_repair'],
            ['key' => 'frm_dispatch', 'name' => '派单与完工', 'node_type' => 'form', 'parent_key' => 'grp_repair'],
            ['key' => 'frm_visit', 'name' => '回访记录', 'node_type' => 'form', 'parent_key' => 'grp_repair'],
        ];

        return Blueprint::fromArray(['app' => ['name' => '物业报修管理'], 'modules' => [['key' => 'repair', 'name' => '物业报修']], 'columns' => $columns])->with('forms', [
            'frm_repair' => FormDocumentFactory::make('报修单', $norm([
                ['key' => 'repair_no', 'label' => '报修单号', 'type' => 'input_text', 'required' => true],
                ['key' => 'community', 'label' => '小区', 'type' => 'select', 'options' => ['阳光小区', '幸福里', '锦绣园']],
                ['key' => 'owner', 'label' => '业主姓名', 'type' => 'input_text'],
                ['key' => 'phone', 'label' => '联系电话', 'type' => 'input_text'],
                ['key' => 'problem', 'label' => '问题描述', 'type' => 'textarea'],
                ['key' => 'repair_fee', 'label' => '维修费用', 'type' => 'number'],
                ['key' => 'repair_hours', 'label' => '维修时长', 'type' => 'number'],
            ])),
            'frm_dispatch' => FormDocumentFactory::make('派单与完工', $norm([
                ['key' => 'dispatch_no', 'label' => '派单单号', 'type' => 'input_text', 'required' => true],
                ['key' => 'technician', 'label' => '维修师傅', 'type' => 'member_picker'],
                ['key' => 'dispatch_time', 'label' => '派单时间', 'type' => 'date_time'],
                ['key' => 'finish_time', 'label' => '完工时间', 'type' => 'date_time'],
                ['key' => 'materials', 'label' => '用料明细', 'type' => 'subform', 'children' => [
                    ['key' => 'mat_name', 'label' => '材料名称', 'type' => 'input_text'],
                    ['key' => 'qty', 'label' => '数量', 'type' => 'number'],
                ]],
                ['key' => 'total_cost', 'label' => '总费用', 'type' => 'number', 'readonly' => true],
            ])),
            'frm_visit' => FormDocumentFactory::make('回访记录', $norm([
                ['key' => 'visit_owner', 'label' => '回访业主', 'type' => 'input_text'],
                ['key' => 'satisfaction', 'label' => '满意度', 'type' => 'radio', 'options' => ['满意', '一般', '不满意']],
                ['key' => 'visit_note', 'label' => '回访内容', 'type' => 'textarea'],
            ])),
        ]);
    }

    private function storeBlueprint(): Blueprint
    {
        $norm = static fn (array $f): array => (new FieldNormalizer)->normalize($f)['fields'];

        return Blueprint::fromArray(['app' => ['name' => '门店巡检与整改管理'], 'columns' => [
            ['key' => 'grp_store', 'name' => '门店巡检', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'frm_insp', 'name' => '巡检记录', 'node_type' => 'form', 'parent_key' => 'grp_store'],
            ['key' => 'frm_fix', 'name' => '整改单', 'node_type' => 'form', 'parent_key' => 'grp_store'],
        ]])->with('forms', [
            'frm_insp' => FormDocumentFactory::make('巡检记录', $norm([
                ['key' => 'store', 'label' => '门店名称', 'type' => 'input_text', 'required' => true],
                ['key' => 'day', 'label' => '巡检日期', 'type' => 'date_time'],
                ['key' => 'sup', 'label' => '督导', 'type' => 'member_picker'],
                ['key' => 'kind', 'label' => '巡检类型', 'type' => 'select', 'options' => ['日常', '专项']],
            ])),
            'frm_fix' => FormDocumentFactory::make('整改单', $norm([
                ['key' => 'fix_store', 'label' => '门店名称', 'type' => 'input_text'],
                ['key' => 'problem', 'label' => '问题描述', 'type' => 'textarea'],
            ])),
        ]);
    }

    private function repairSession(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $s = $sessions->create(7, 42, '物业报修管理', SessionMode::Studio);
        $bp = $this->repairBlueprint();
        $outline = Blueprint::fromArray(['app' => ['name' => '物业报修管理'], 'modules' => [['key' => 'repair', 'name' => '物业报修']], 'columns' => $bp->columns()]);

        foreach ([Stage::Clarify, Stage::Outline] as $stage) {
            $sessions->beginGeneration($s, $stage);
            $sessions->completeGeneration($s, $stage, $outline, 42);
            $sessions->confirmStage($s, 42);
        }

        $sessions->beginGeneration($s, Stage::Fields);
        $sessions->completeGeneration($s, Stage::Fields, $bp, 42);
        $s->refresh()->update(['phase' => SessionPhase::Ready->value]);

        return $s->refresh();
    }

    private function patcher(): BlueprintPatcher
    {
        return new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog);
    }

    private function latest(AiGenSession $s): Blueprint
    {
        return app(BlueprintRepository::class)->latest($s->refresh());
    }

    private function fid(AiGenSession $s, string $form, string $label): string
    {
        $field = collect($this->latest($s)->fields($form))->firstWhere('label', $label);
        $this->assertNotNull($field, '没有字段 '.$label);

        return (string) $field['id'];
    }

    /** 第 n 次调模型时的完整提示词（system + user） */
    private function prompt(int $n): string
    {
        return implode("\n", array_map(static fn (array $m): string => (string) ($m['content'] ?? ''), $this->llm->calls[$n]['messages'] ?? []));
    }
}
