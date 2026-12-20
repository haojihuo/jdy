<?php

namespace Tests\Feature;

use App\Domain\Expert\AnswerLimits;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Artifacts\PrintLayout;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\ChoiceLiterals;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\CapabilityGaps;
use App\Domain\Generation\Modify\ChangeDiff;
use App\Domain\Generation\Modify\ExecutionReport;
use App\Domain\Generation\Modify\ModifyOps;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\Modify\Ops\FieldSense;
use App\Domain\Generation\Prompt\ModifyPrompt;
use App\Domain\Generation\SessionMode;
use App\Domain\Generation\SessionPhase;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Stages\ClarifyService;
use App\Infrastructure\DeepSeek\DeepSeekClient;
use App\Jobs\ImportBlueprintJob;
use App\Infrastructure\Llm\ModelHealth;
use App\Models\AiGenSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * W3：大系统规模验证（product/cube-ai-design/大系统规模验证-20261217.md）的 4 个问题 + 表单 / 审批 / 打印聪明化。
 * 用的是会话 42 发布时的真实蓝图（60 张表，tests/Fixtures/plan/session42/blueprint-561.json，只读导出），
 * 假模型的输入是报告里的原话和当时模型真实给出的 ops。
 */
class W3SmartFormsTest extends TestCase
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
    // 问题 1：同一批里建新表 + 对新表做字段级操作；修正轮原样重复就停
    // =====================================================================

    /** M1：「再加一张危化品储存区专项检查单…发现问题要能拍照」，同一批里对新表排序、改项、挂工具不再被拒三轮 */
    public function test_m1_field_ops_on_a_form_added_in_the_same_batch_are_kept_as_requirements(): void
    {
        $ops = $this->m1bOps();
        // 当时被拒的那类：对新表的字段级操作（新表还没有字段）
        $ops[] = ['op' => 'reorder_fields', 'formKey' => 'frm_hazchem_storage_inspection', 'fieldIds' => ['record_no', 'inspect_date']];
        $ops[] = ['op' => 'update_field', 'formKey' => 'frm_hazchem_storage_inspection', 'fieldId' => 'site_photos', 'set' => ['required' => true]];
        $ops[] = ['op' => 'set_formula', 'formKey' => 'frm_hazchem_storage_inspection', 'field' => ['label' => '发现问题数'], 'formula' => 'COUNT([检查项与结果-问题描述])'];

        $r = $this->patcher()->apply($this->fixture(), $ops);

        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $column = $r['blueprint']->findColumn('frm_hazchem_storage_inspection');
        $this->assertNotNull($column);
        $purpose = (string) $column['purpose'];
        $this->assertStringContainsString('问题照片（图片）', $purpose);
        $this->assertStringContainsString('现场照片', $purpose);
        $this->assertStringContainsString('还要：', $purpose);
        $this->assertStringContainsString('自动算', $purpose);
    }

    /** 同一份出错的 ops 连着来两次：第二次就停，能落的落下，落不了的用人话说，不再花第三次 */
    public function test_identical_repair_output_stops_at_the_second_call_and_keeps_what_worked(): void
    {
        $s = $this->store();
        $bad = ['reply' => '好的，已改。', 'needs_clarification' => false, 'ops' => [
            ['op' => 'rename_node', 'formKey' => 'frm_hot_work_permit', 'nodeId' => 'appr_2', 'name' => '安全科审核'],
            ['op' => 'update_field', 'formKey' => 'frm_hot_work_permit', 'fieldId' => 'fld_999', 'set' => ['required' => true]],
        ]];
        $this->llm->pushJson($bad)->pushJson($bad)->pushJson(['reply' => '不该用到', 'needs_clarification' => false, 'ops' => []]);

        $r = app(ModifyService::class)->modify($s, '安全管理员审核改叫安全科审核，监护人必须填', [], 42);

        $this->assertSame(1, $this->llm->remaining(), '第三次不该再调模型');
        $this->assertStringContainsString('没做成', $r['reply']);
        $this->assertStringContainsString('先停下没再多花点数', $r['reply']);
        $names = array_column(ChangeDiff::flat(ChangeDiff::nodesOf(ChangeDiff::flowOf($this->latest($s), 'frm_hot_work_permit'), $this->latest($s), 'frm_hot_work_permit', null), true), 'name');
        $this->assertContains('安全科审核', $names);
    }

    public function test_identical_repair_output_with_nothing_doable_says_nothing_changed(): void
    {
        $s = $this->store();
        $bad = ['reply' => '好的。', 'needs_clarification' => false, 'ops' => [
            ['op' => 'update_field', 'formKey' => 'frm_hot_work_permit', 'fieldId' => 'fld_999', 'set' => ['required' => true]],
        ]];
        $this->llm->pushJson($bad)->pushJson($bad)->pushJson(['reply' => '不该用到', 'needs_clarification' => false, 'ops' => []]);

        $r = app(ModifyService::class)->modify($s, '那个必须填', [], 42);

        $this->assertSame(1, $this->llm->remaining());
        $this->assertStringContainsString('这次系统里没有改动', $r['reply']);
        $this->assertStringContainsString('没有再多花点数', $r['reply']);
    }

    // =====================================================================
    // 问题 2：做了的改动不再说成「没做到」
    // =====================================================================

    /** M1b：新表的检查项明细、拍照、打印、安全管理员确认都在 ops 里，方案条目一条都不该列成没做到 */
    public function test_m1b_plan_items_are_recognised_as_done(): void
    {
        $p = $this->proposal('m1b');
        $before = $this->fixture();
        $after = $this->patcher()->apply($before, $p['ops'])['blueprint'];
        $diff = ChangeDiff::between($before, $after, app(PatternCatalog::class));

        foreach ($p['plan']['items'] as $item) {
            $this->assertTrue(ExecutionReport::covered(trim($item['title'].' '.$item['detail']), $diff, $after), '应算做到了：'.$item['title']);
        }

        $report = ExecutionReport::build($before, $after, $diff, $p['said'], $p['plan']['items']);
        $this->assertSame([], array_values(array_filter($report['audit']['unmet'], static fn (string $l): bool => str_contains($l, '没有对应的改动'))));
    }

    /** M3：「车间主任审批挪到最前面」detail 里引了原话「先车间主任批」，move_node 做了就不是没做到 */
    public function test_m3_moved_node_with_quoted_user_words_is_recognised_as_done(): void
    {
        $p = $this->proposal('m3');
        $before = $this->fixture();
        $patched = $this->patcher()->apply($before, $p['ops']);
        $this->assertTrue($patched['validation']->passed());
        $after = $patched['blueprint'];
        $diff = ChangeDiff::between($before, $after, app(PatternCatalog::class));

        foreach ($p['plan']['items'] as $item) {
            $this->assertTrue(ExecutionReport::covered(trim($item['title'].' '.$item['detail']), $diff, $after), '应算做到了：'.$item['title']);
        }

        $report = ExecutionReport::build($before, $after, $diff, $p['said'], $p['plan']['items']);
        $this->assertStringNotContainsString('车间主任审批挪到最前面」这次没有对应的改动', implode("\n", $report['audit']['unmet']));
    }

    /** 引号里是系统里真有、却没改到的名字：照样算没做到（不放松原来的规矩） */
    public function test_quoted_real_name_that_was_not_touched_is_still_unmet(): void
    {
        $before = $this->fixture();
        $after = $this->patcher()->apply($before, $this->proposal('m3')['ops'])['blueprint'];
        $diff = ChangeDiff::between($before, $after, app(PatternCatalog::class));

        $this->assertFalse(ExecutionReport::covered('「隐患整改通知单」加一个整改照片', $diff, $after));
    }

    // =====================================================================
    // 问题 3：追问答案是硬约束
    // =====================================================================

    public function test_unchosen_clarify_options_exclude_their_forms(): void
    {
        $limits = AnswerLimits::of($this->clarified());

        foreach (['盲板抽堵安全作业票', '动土作业许可证', '断路作业许可证', '重大危险源档案', '重大危险源定期检测记录'] as $name) {
            $this->assertNotNull($limits->excludes($name), $name.' 应排除');
        }

        foreach (['动火作业许可证', '受限空间作业许可证', '临时用电作业许可证', '吊装作业许可证', '危险化学品出入库记录', '重大隐患挂牌督办', '特种设备档案', '职业健康体检记录'] as $name) {
            $this->assertNull($limits->excludes($name), $name.' 不应排除');
        }

        $this->assertStringContainsString('盲板抽堵', $limits->promptText());
        $this->assertStringContainsString('重大危险源', $limits->promptText());
    }

    public function test_outline_columns_drop_forms_the_answers_ruled_out(): void
    {
        $columns = $this->fixture()->columns();
        $columns[] = ['key' => 'frm_blind_plate_permit', 'name' => '盲板抽堵作业许可证', 'node_type' => 'flow_form', 'parent_key' => 'grp_special_work'];
        $columns[] = ['key' => 'frm_road_closure_permit', 'name' => '断路作业许可证', 'node_type' => 'flow_form', 'parent_key' => 'grp_special_work'];

        $trimmed = AnswerLimits::of($this->clarified())->trimColumns($columns);
        $dropped = array_column($trimmed['dropped'], 'name');

        $this->assertContains('盲板抽堵作业许可证', $dropped);
        $this->assertContains('断路作业许可证', $dropped);
        $this->assertContains('重大危险源档案', $dropped);
        $this->assertNotContains('动火作业许可证', $dropped);
        $this->assertStringContainsString('追问时没选', $trimmed['dropped'][0]['why']);
        $this->assertContains('动火作业许可证', array_column($trimmed['columns'], 'name'));
    }

    public function test_answer_named_in_the_intent_is_not_excluded(): void
    {
        $this->assertNull(AnswerLimits::of($this->clarified(), '我们也有盲板抽堵作业要管')->excludes('盲板抽堵作业许可证'));
    }

    // =====================================================================
    // 问题 4：单选题只推荐一个
    // =====================================================================

    public function test_single_choice_question_keeps_only_one_recommendation(): void
    {
        $questions = [[
            'key' => 'deadline_style', 'title' => '整改期限按什么定？', 'type' => 'single',
            'options' => [
                ['key' => 'by_days', 'label' => '按天数（下达后几天内）', 'recommended' => true],
                ['key' => 'by_date', 'label' => '按具体日期', 'recommended' => true],
            ],
        ], [
            'key' => 'kinds', 'title' => '哪些作业？', 'type' => 'multiple',
            'options' => [['key' => 'a', 'label' => '动火', 'recommended' => true], ['key' => 'b', 'label' => '高处', 'recommended' => true]],
        ]];

        $out = ClarifyService::alignWithWords($questions, '我们是化工厂');

        $this->assertSame([true, false], array_column($out[0]['options'], 'recommended'));
        $this->assertSame([true, true], array_column($out[1]['options'], 'recommended'), '多选题不动');

        $said = ClarifyService::alignWithWords($questions, '整改期限我们一般写按具体日期');
        $this->assertSame([false, true], array_column($said[0]['options'], 'recommended'));
    }

    // =====================================================================
    // 表单：公式、编号、带出、按名字补类型
    // =====================================================================

    public function test_set_formula_overdue_days_and_total(): void
    {
        $before = $this->fixture();
        $r = $this->patcher()->apply($before, [
            ['op' => 'set_formula', 'formKey' => 'frm_hazard_rectify_notice', 'field' => ['label' => '超期天数', 'type' => 'number'], 'formula' => 'DATEDIFF(TODAY(), [整改期限])'],
            ['op' => 'set_formula', 'formKey' => 'frm_hazard_rectify_notice', 'fieldId' => 'fld_25', 'formula' => 'SUM([整改措施明细-措施费用（元）])'],
        ]);

        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $fields = array_column($r['blueprint']->fields('frm_hazard_rectify_notice'), null, 'label');
        $this->assertSame('formula', $fields['超期天数']['specialSettings']['defaultMode'] ?? null);
        $this->assertStringContainsString('整改期限', (string) $fields['超期天数']['specialSettings']['defaultFormulaText']);
        $this->assertSame('formula', $fields['措施费用合计（元）']['specialSettings']['defaultMode'] ?? null);

        $diff = ChangeDiff::between($before, $r['blueprint'], app(PatternCatalog::class));
        $this->assertContains('field_formula', array_column($diff->items, 'kind'));
        $this->assertStringContainsString('自动算', $diff->haystack());
        // 「这个要能算出来」做了就不再说「设不了公式」
        $this->assertSame([], CapabilityGaps::unmet('措施费用合计要能自动算出来', $diff, $r['blueprint']));
    }

    public function test_set_formula_with_unknown_reference_is_rejected_with_the_field_list(): void
    {
        $r = $this->patcher()->apply($this->fixture(), [
            ['op' => 'set_formula', 'formKey' => 'frm_hazard_rectify_notice', 'fieldId' => 'fld_25', 'formula' => '[不存在的项] * 2'],
        ]);

        $this->assertFalse($r['validation']->passed());
    }

    public function test_set_serial_rule_and_set_fill(): void
    {
        $before = $this->fixture();
        $r = $this->patcher()->apply($before, [
            ['op' => 'set_serial_rule', 'formKey' => 'frm_hot_work_permit', 'prefix' => 'DH', 'date' => 'yyyyMMdd', 'digits' => 3, 'reset' => 'day'],
            ['op' => 'set_fill', 'formKey' => 'frm_hazard_rectify_notice', 'fieldId' => 'fld_19', 'fills' => [['from' => '联系人', 'to' => '外委单位联系人'], ['from' => '联系电话', 'to' => '外委单位电话']]],
        ]);

        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $serial = $r['blueprint']->fields('frm_hot_work_permit')[0];
        $this->assertSame('serial_number', $serial['type']);
        $this->assertSame('DH', $serial['specialSettings']['rules'][0]['value'] ?? null);

        $byLabel = array_column($r['blueprint']->fields('frm_hazard_rectify_notice'), null, 'label');
        $this->assertArrayHasKey('外委单位电话', $byLabel);
        $this->assertTrue((bool) $byLabel['外委单位电话']['readonly']);
        $rules = $byLabel['外委单位']['specialSettings']['mappingRules'];
        $this->assertSame(['外委单位联系人', '外委单位电话'], array_column($rules, 'targetFieldLabel'));

        $diff = ChangeDiff::between($before, $r['blueprint'], app(PatternCatalog::class));
        $this->assertContains('field_serial', array_column($diff->items, 'kind'));
        $this->assertContains('field_fill', array_column($diff->items, 'kind'));
        $this->assertTrue(ExecutionReport::covered('选了外委单位自动带出联系人和电话', $diff, $r['blueprint']));
    }

    public function test_field_sense_fixes_obviously_wrong_types(): void
    {
        $this->assertSame('image_upload', FieldSense::refine(['label' => '问题照片', 'type' => 'input_text'])['type']);
        $this->assertSame('number', FieldSense::refine(['label' => '整改费用', 'type' => 'input_text'])['type']);
        $this->assertSame('money', FieldSense::refine(['label' => '整改费用'])['semantic']);
        $this->assertSame('date_time', FieldSense::refine(['label' => '完成日期'])['type']);
        $this->assertSame('member_picker', FieldSense::refine(['label' => '整改责任人'])['type']);
        // 写了单行文本的人名不动（可能是外单位的人）
        $this->assertSame('input_text', FieldSense::refine(['label' => '整改责任人', 'type' => 'input_text'])['type']);
        // 写了别的类型照写的来
        $this->assertSame('textarea', FieldSense::refine(['label' => '问题照片说明', 'type' => 'textarea'])['type']);
        $this->assertSame('image_upload', FieldSense::refine(['label' => '明细', 'type' => 'subform', 'children' => [['label' => '现场照片']]])['children'][0]['type']);
    }

    // =====================================================================
    // 审批：条件分支、抄送、手写签名
    // =====================================================================

    /** 「超过一万要老板批」 */
    public function test_condition_branch_for_big_amounts(): void
    {
        $before = $this->fixture();
        $r = $this->patcher()->apply($before, [
            ['op' => 'add_condition_branch', 'formKey' => 'frm_hazard_rectify_notice', 'fieldId' => 'fld_16', 'operator' => 'gt', 'value' => '一万',
                'name' => '资金超过一万', 'steps' => [['name' => '总经理审批', 'approver' => ['mode' => 'deptLeader', 'deptLeaderLevel' => 3]]]],
        ]);

        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $flow = ChangeDiff::flowOf($r['blueprint'], 'frm_hazard_rectify_notice');
        $cond = array_values(array_filter($flow['flow']['nodes'], static fn (array $n): bool => $n['type'] === 'condition'))[0];
        $this->assertCount(2, $cond['branches']);
        $this->assertSame(1, count(array_filter($cond['branches'], static fn (array $b): bool => $b['isDefault'])));
        $rule = $cond['branches'][0]['condition']['rules'][0];
        $this->assertSame(['fld_16', 'gt', '10000'], [$rule['fieldId'], $rule['operator'], $rule['value']]);
        $this->assertSame('总经理审批', $cond['branches'][0]['children'][0]['name']);
        $ids = array_column(ChangeDiff::flat($flow['flow']['nodes']), 'id');
        $this->assertSame(count($ids), count(array_unique($ids)), '节点 id 不能撞');

        $diff = ChangeDiff::between($before, $r['blueprint'], app(PatternCatalog::class));
        $this->assertContains('branch_added', array_column($diff->items, 'kind'));
        $this->assertTrue(ExecutionReport::covered('整改资金超过一万要总经理批', $diff, $r['blueprint']));
    }

    public function test_condition_branch_on_unknown_option_is_rejected(): void
    {
        $r = $this->patcher()->apply($this->fixture(), [
            ['op' => 'add_condition_branch', 'formKey' => 'frm_hazard_rectify_notice', 'fieldId' => 'fld_4', 'operator' => 'eq', 'value' => '特别重大',
                'steps' => [['name' => '分管副总审批', 'approver' => ['mode' => 'deptLeader', 'deptLeaderLevel' => 2]]]],
        ]);

        $this->assertFalse($r['validation']->passed());
        $this->assertStringContainsString('没有「特别重大」这个选项', json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
    }

    public function test_cc_and_signature_on_a_node(): void
    {
        $before = $this->fixture();
        $r = $this->patcher()->apply($before, [
            ['op' => 'set_node_cc', 'formKey' => 'frm_hot_work_permit', 'nodeId' => 'appr_4', 'cc' => ['mode' => 'memberField', 'memberFieldCode' => 'safety_officer']],
            ['op' => 'set_node_signature', 'formKey' => 'frm_hot_work_permit', 'nodeId' => 'appr_3', 'enabled' => true, 'required' => true],
        ]);

        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $nodes = array_column(ChangeDiff::flowOf($r['blueprint'], 'frm_hot_work_permit')['flow']['nodes'], null, 'id');
        $this->assertSame('memberField', $nodes['appr_4']['cc']['mode']);
        $this->assertTrue($nodes['appr_3']['signature']['enabled']);

        $diff = ChangeDiff::between($before, $r['blueprint'], app(PatternCatalog::class));
        $kinds = array_column($diff->items, 'kind');
        $this->assertContains('node_cc', $kinds);
        $this->assertContains('node_signature', $kinds);
        $this->assertTrue(ExecutionReport::covered('批完抄送给安全管理员', $diff, $r['blueprint']));
        $this->assertSame([], CapabilityGaps::unmet('车间主任审批时要手写签字', $diff, $r['blueprint']));
    }

    // =====================================================================
    // 打印
    // =====================================================================

    /** 会话 42 的 22 个「档案」版式里，带明细的单据打出来没明细（「缺子表 8」）：展开时补上明细表格 */
    public function test_simple_record_with_a_subform_prints_the_detail_table(): void
    {
        $blueprint = $this->fixture();
        $pattern = app(PatternCatalog::class)->print('simple_record');
        $fields = $blueprint->fields('frm_contractor_profile');

        $blocks = PrintLayout::blocks($pattern['skeleton'], [], $fields);
        $this->assertContains('subform_table', array_column($blocks, 'type'));
    }

    /** 要审批的单据，通用版式的签字栏按审批步骤来；编号排表头第一个 */
    public function test_generic_print_signatures_follow_the_approval_steps(): void
    {
        $params = PrintLayout::enrich($this->fixture(), 'frm_hazard_rectify_notice', 'standard_document', ['headerFieldKeys' => ['hazard', 'notice_no', 'issue_date']]);

        $this->assertSame(['填表人', '负责人', '安全管理员'], $params['signatureLabels']);
        $this->assertSame('notice_no', $params['headerFieldKeys'][0]);

        // 行业骨架（作业票）的签字栏是法定叫法，不换
        $permit = PrintLayout::enrich($this->fixture(), 'frm_hot_work_permit', 'work_permit', []);
        $this->assertArrayNotHasKey('signatureLabels', $permit);
    }

    /** 「打印的时候加个签字栏」「把明细打成表格」 */
    public function test_update_print_signature_row_and_detail_table(): void
    {
        $before = $this->fixture();
        $r = $this->patcher()->apply($before, [
            ['op' => 'update_print', 'formKey' => 'frm_hazard_rectify_notice', 'set' => ['signatureLabels' => ['经办人', '安全科', '分管领导'], 'subformFieldKey' => '整改措施明细']],
        ]);

        $this->assertTrue($r['validation']->passed(), json_encode($r['validation']->toArray(), JSON_UNESCAPED_UNICODE));
        $template = array_values(array_filter($r['blueprint']->printTemplates(), static fn (array $t): bool => $t['__columnKey'] === 'frm_hazard_rectify_notice'))[0];
        $this->assertSame(['经办人', '安全科', '分管领导'], $template['params']['signatureLabels']);
        $this->assertSame('rectify_plan', $template['params']['subformFieldKey']);
        $cells = json_encode($template['data']['cells'], JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString('分管领导：', $cells);

        $diff = ChangeDiff::between($before, $r['blueprint'], app(PatternCatalog::class));
        $this->assertStringContainsString('签字栏：经办人、安全科、分管领导', $diff->haystack());
        $this->assertTrue(ExecutionReport::covered('打印的时候加个签字栏', $diff, $r['blueprint']));
        $this->assertSame([], CapabilityGaps::unmet('打印的时候加个签字栏', $diff, $r['blueprint']));
    }

    public function test_update_print_rejects_unknown_keys(): void
    {
        $r = $this->patcher()->apply($this->fixture(), [['op' => 'update_print', 'formKey' => 'frm_hazard_rectify_notice', 'set' => ['qrcode' => true]]]);

        $this->assertFalse($r['validation']->passed());
    }

    // =====================================================================
    // 提示词与能力说明
    // =====================================================================

    public function test_new_ops_are_registered_and_documented(): void
    {
        foreach (['set_formula', 'set_serial_rule', 'set_fill', 'add_condition_branch', 'set_node_cc', 'set_node_signature', 'update_print'] as $op) {
            $this->assertContains($op, ModifyOps::ALLOWED);
            $this->assertStringContainsString('"'.$op.'"', ModifyOps::outputSpec(false));
            $this->assertStringContainsString('"'.$op.'"', ModifyOps::outputSpec(true));
        }

        $this->assertStringNotContainsString('bind_ai_tool', ModifyOps::outputSpec(false));
        $smart = ModifyPrompt::smartSection();
        foreach (['要能拍照', '超过一万要老板批', '财务和法务都同意', '定位', '把明细打成表格', '签字'] as $saying) {
            $this->assertStringContainsString($saying, $smart);
        }
    }

    public function test_location_and_signature_gaps_are_explained_honestly(): void
    {
        $after = $this->fixture();
        $diff = ChangeDiff::between($after, $after);

        $gaps = array_column(CapabilityGaps::unmet('巡检的时候要能定位，打卡位置要记下来', $diff, $after), 'text', 'kind');
        $this->assertArrayHasKey(CapabilityGaps::LOCATION, $gaps);
        $this->assertStringContainsString('没有定位控件', $gaps[CapabilityGaps::LOCATION]);

        $gaps = array_column(CapabilityGaps::unmet('要签字', $diff, $after), 'text', 'kind');
        $this->assertStringContainsString('手写签名', $gaps[CapabilityGaps::SIGNATURE]);
    }

    // =====================================================================
    // 公式里拿选项 key 比较（会话 42：「[体检结论] = "recheck"」永远不成立）
    // =====================================================================

    /** 生成时：模型给了选项 key，公式照 key 写 → 换成平台存的值（标题） */
    public function test_generated_formula_compares_choice_fields_by_stored_label(): void
    {
        $out = (new FieldNormalizer)->normalize([
            ['key' => 'conclusion', 'label' => '体检结论', 'type' => 'radio', 'options' => [
                ['key' => 'normal', 'label' => '未见异常'], ['key' => 'recheck', 'label' => '复查'], ['key' => 'suspected', 'label' => '疑似职业病'],
            ]],
            ['key' => 'need_recheck', 'label' => '是否需复查', 'type' => 'input_text',
                'formula' => 'IF(OR([conclusion] = "recheck", "suspected" = [conclusion]), "是", "否")'],
        ]);

        $formula = (string) array_column($out['fields'], null, 'label')['是否需复查']['specialSettings']['defaultFormulaText'];
        $this->assertSame('IF(OR([体检结论] = "复查", "疑似职业病" = [体检结论]), "是", "否")', $formula);
        $this->assertContains('field.formula.option_literal_fixed', array_column($out['notes'], 'code'));
    }

    /** 比的值选项里根本没有：整条丢掉并说明，不留一条永远算错的公式 */
    public function test_generated_formula_comparing_a_missing_option_is_dropped(): void
    {
        $out = (new FieldNormalizer)->normalize([
            ['key' => 'result', 'label' => '考试结果', 'type' => 'radio', 'options' => ['合格', '不合格']],
            ['key' => 'retake', 'label' => '是否补考', 'type' => 'input_text', 'formula' => 'IF([result] = "缺考", "是", "否")'],
        ]);

        $retake = array_column($out['fields'], null, 'label')['是否补考'];
        $this->assertNotSame('formula', $retake['specialSettings']['defaultMode'] ?? null);
        $this->assertContains('field.formula.unknown_option', array_column($out['notes'], 'code'));
    }

    /** 已生成的会话 42 蓝图：key 早丢了，按词义找回对应的选项；再跑一遍什么都不变 */
    public function test_session42_choice_key_formulas_are_repaired(): void
    {
        $repaired = ChoiceLiterals::repairForms($this->fixture()->forms());
        $text = static fn (string $form, string $label): string => (string) array_column($repaired['forms'][$form]['fieldSchema'], null, 'label')[$label]['specialSettings']['defaultFormulaText'];

        $this->assertSame('IF(OR([体检结论] = "复查", [体检结论] = "疑似职业病"), "是", "否")', $text('frm_oh_health_exam', '是否需复查'));
        $this->assertStringContainsString('[评定等级] = "重大风险（红）"', $text('frm_risk_evaluation', '是否重大风险'));
        $this->assertStringContainsString('[评价方法] = "LEC 作业条件危险性分析"', $text('frm_risk_evaluation', '风险值 D'));
        $this->assertStringContainsString('[落实状态] <> "已落实"', $text('frm_risk_control_measure', '是否逾期'));
        $this->assertStringContainsString('[考试结果] = "不合格"', $text('frm_special_work_training', '是否需补考'));
        $this->assertStringContainsString('[验收结论] = "合格闭环"', $text('frm_hazard_rectify_acceptance', '是否闭环'));
        $this->assertCount(7, $repaired['fixed']);
        $this->assertSame([], $repaired['unknown']);

        $again = ChoiceLiterals::repairForms($repaired['forms']);
        $this->assertSame([], $again['fixed']);
        $this->assertEquals($repaired['forms'], $again['forms']);
    }

    /** 同步 / 首次发布前也纠正（ImportBlueprintJob） */
    public function test_publish_payload_gets_choice_literals_fixed(): void
    {
        $data = json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/session42/blueprint-561.json')), true);
        $fixed = ImportBlueprintJob::withChoiceLiteralsFixed($data);
        $field = array_column($fixed['forms']['frm_special_work_training']['fieldSchema'], null, 'label')['是否需补考'];

        $this->assertStringContainsString('"不合格"', (string) $field['specialSettings']['defaultFormulaText']);
    }

    /** 下次修改时顺手纠正：存下来的蓝图里改好了，但不算进这次的改动清单 */
    public function test_next_modify_repairs_choice_key_formulas_without_listing_them(): void
    {
        $s = $this->store();
        $this->llm->pushJson(['reply' => '改好了。', 'needs_clarification' => false, 'ops' => [
            ['op' => 'rename_node', 'formKey' => 'frm_hot_work_permit', 'nodeId' => 'appr_2', 'name' => '安全科审核'],
        ]]);

        $r = app(ModifyService::class)->modify($s, '安全管理员审核改叫安全科审核', [], 42);

        $field = collect($this->latest($s)->fields('frm_oh_health_exam'))->firstWhere('label', '是否需复查');
        $this->assertStringContainsString('"复查"', (string) $field['specialSettings']['defaultFormulaText']);
        $this->assertStringNotContainsString('是否需复查', $r['reply']);
    }

    // =====================================================================
    // 工具
    // =====================================================================

    private function fixture(): Blueprint
    {
        static $data = null;
        $data ??= json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/session42/blueprint-561.json')), true);

        return Blueprint::fromArray($data);
    }

    private function clarified(): Blueprint
    {
        return Blueprint::fromArray(json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/session42/blueprint-556.json')), true));
    }

    /** @return array{said: string, plan: array, ops: array} */
    private function proposal(string $name): array
    {
        return json_decode((string) file_get_contents(base_path('tests/Fixtures/plan/session42/proposal-'.$name.'.json')), true);
    }

    private function m1bOps(): array
    {
        return $this->proposal('m1b')['ops'];
    }

    private function patcher(): BlueprintPatcher
    {
        return new BlueprintPatcher(app(PatternCatalog::class), new DataFlowCatalog);
    }

    private function latest(AiGenSession $s): Blueprint
    {
        return app(BlueprintRepository::class)->latest($s->refresh());
    }

    private function store(): AiGenSession
    {
        $sessions = app(SessionService::class);
        $s = $sessions->create(7, 42, '化工安全生产管理', SessionMode::Studio);
        $blueprint = $this->fixture();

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
}
