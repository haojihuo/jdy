<?php

namespace Tests\Unit;

use App\Domain\Expert\PlainReply;
use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Modify\BlueprintPatcher;
use App\Domain\Generation\Modify\ModifyService;
use PHPUnit\Framework\TestCase;

/**
 * H1（2026-12-20，会话 120 的「报表建不成 + 报错说不清」）：
 *  1. 槽位按 fld_N 编号写也认；
 *  2. 数据源找不到时说人话、列可选的表，不再是「栏目  不存在」；
 *  3. 版式默认的表单名对不上时按槽位命中率自动挑数据源，挑不准就不挑；
 *  4. DataFlowBuilder 缺哪几项写进驳回原因（修正轮和「没做到」都看得到）；
 *  5. 说话层在「没做到」的句子里不把「栏目」换成「菜单」；
 *  6. 对话里能开语音输入（voiceInput），设计器才有的设置不再说「平台不支持」。
 */
class H1DataFlowRepairTest extends TestCase
{
    private static ?array $flows = null;

    /** 安全生产知识包里的两条预警版式（照抄会话 120 用到的） */
    private static function flow(string $code): array
    {
        if (self::$flows === null) {
            $pack = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/experts/safety_production.json'), true);
            self::$flows = [];
            foreach ($pack['data_flows'] as $flow) {
                self::$flows[$flow['code']] = $flow;
            }
        }

        return self::$flows[$code];
    }

    private function catalog(): DataFlowCatalog
    {
        return (new DataFlowCatalog)->withExpertFlows([
            'cert_expiry_alert' => self::flow('cert_expiry_alert'),
            'hazard_overdue_alert' => self::flow('hazard_overdue_alert'),
        ]);
    }

    private function patcher(bool $published = false): BlueprintPatcher
    {
        return new BlueprintPatcher(new PatternCatalog, $this->catalog(), [], $published);
    }

    private static function f(int $n, string $code, string $label, string $type = 'input_text', ?string $parent = null): array
    {
        return ['id' => 'fld_'.$n, 'code' => $code, 'label' => $label, 'type' => $type, 'parentId' => $parent, 'order' => $n, 'required' => false, 'specialSettings' => []];
    }

    /** 和会话 120 同一种情形：证书台账叫「特种作业操作证台账」，字段名和版式里的不完全一样 */
    private static function certLedger(): array
    {
        return [
            self::f(1, 'cert_no', '证书编号'),
            self::f(2, 'holder_name', '持证人员姓名'),
            self::f(3, 'holder_dept', '所属部门', 'department_picker'),
            self::f(4, 'work_category', '作业类别', 'select'),
            self::f(5, 'valid_until', '有效期至', 'date_time'),
            self::f(6, 'cert_status', '证书状态', 'radio'),
            self::f(7, 'days_to_expire', '距到期天数', 'number'),
            self::f(8, 'review_records', '复审换证记录', 'subform'),
            self::f(9, 'review_date', '复审日期', 'date_time', 'fld_8'),
            self::f(10, 'remark', '备注', 'textarea'),
            self::f(11, 'holder', '持证人员', 'select_data'),
        ];
    }

    private static function renewalLedger(): array
    {
        return [
            self::f(1, 'ledger_no', '台账编号', 'serial_number'),
            self::f(2, 'cert_no', '证书编号'),
            self::f(3, 'holder_name', '持证人姓名'),
            self::f(4, 'work_category', '作业类别', 'select'),
            self::f(5, 'due_date', '应办复审日期', 'date_time'),
            self::f(6, 'handle_status', '办理状态', 'select'),
            self::f(7, 'handler', '经办安全员', 'member_picker'),
            self::f(8, 'overdue_days', '逾期天数', 'number'),
        ];
    }

    private function blueprint(array $forms): Blueprint
    {
        $columns = [];
        $schemas = [];
        foreach ($forms as $key => [$name, $fields]) {
            $columns[] = ['key' => $key, 'name' => $name, 'node_type' => 'form', 'parent_key' => null, 'module' => 'cert'];
            $schemas[$key] = ['title' => $name, 'fieldSchema' => $fields];
        }

        return Blueprint::fromArray(['app' => ['name' => '特种作业人员管理'], 'columns' => $columns, 'forms' => $schemas, 'data_flows' => []]);
    }

    private function system(): Blueprint
    {
        return $this->blueprint([
            'frm_cert_ledger' => ['特种作业操作证台账', self::certLedger()],
            'frm_renewal_ledger' => ['复审换证办理台账', self::renewalLedger()],
        ]);
    }

    private static function errors(array $outcome): array
    {
        return array_map(static fn ($i) => $i->message, $outcome['validation']->errors());
    }

    private static function hints(array $outcome): array
    {
        return array_map(static fn ($i) => (string) $i->hint, $outcome['validation']->errors());
    }

    // ---------- 1. fld_N ----------

    public function test_builder_accepts_field_ids_in_slot_overrides(): void
    {
        $outcome = (new DataFlowBuilder)->build(self::flow('hazard_overdue_alert'), ['slotFieldKeys' => [
            'no' => 'fld_1', 'level' => 'fld_4', 'dept' => 'fld_7', 'owner' => 'fld_3 持证人姓名(单行文本)', 'due' => 'fld_5', 'status' => 'fld_6（code=handle_status）',
        ]], self::renewalLedger(), 'frm_renewal_ledger', '复审换证办理台账');

        $this->assertNotSame([], $outcome['data']['nodes'], json_encode($outcome['notes'], JSON_UNESCAPED_UNICODE));
        $this->assertSame('ledger_no', $outcome['slots']['no']['code']);
        $this->assertSame('holder_name', $outcome['slots']['owner']['code']);
        $this->assertSame('handle_status', $outcome['slots']['status']['code']);
        $this->assertTrue(DataFlowBuilder::validate($outcome['data'], 'x')->passed());
    }

    public function test_subform_field_ids_are_still_not_usable(): void
    {
        $outcome = (new DataFlowBuilder)->build(self::flow('cert_expiry_alert'), ['slotFieldKeys' => ['due' => 'fld_9', 'user' => 'fld_2']], self::certLedger(), 'k', '证书台账');

        // fld_9 是明细里的项，不认；由默认别名「有效期至」接上
        $this->assertSame('valid_until', $outcome['slots']['due']['code']);
    }

    public function test_builder_reports_every_missing_slot(): void
    {
        $outcome = (new DataFlowBuilder)->build(self::flow('hazard_overdue_alert'), [], self::certLedger(), 'frm_cert_ledger', '特种作业操作证台账');

        $this->assertSame([], $outcome['data']['nodes']);
        $this->assertSame('data_flow.slot_unmapped', $outcome['notes'][0]['code']);
        $text = implode("\n", array_column($outcome['notes'], 'message'));
        $this->assertStringContainsString('隐患编号', $text);
        $this->assertStringContainsString('隐患等级', $text);
        $this->assertStringContainsString('整改责任人', $text);
    }

    public function test_patcher_builds_flow_from_field_id_slots(): void
    {
        $out = $this->patcher()->apply($this->system(), [[
            'op' => 'regenerate_data_flow', 'flowCode' => 'hazard_overdue_alert', 'formKey' => 'frm_renewal_ledger', 'name' => '复审逾期预警',
            'params' => ['slotFieldKeys' => ['no' => 'fld_1', 'level' => 'fld_4', 'dept' => 'fld_7', 'owner' => 'fld_3', 'due' => 'fld_5', 'status' => 'fld_6']],
        ]]);

        $this->assertTrue($out['validation']->passed(), implode("\n", self::errors($out)));
        $flow = $out['blueprint']->dataFlows()[0];
        $this->assertSame('frm_renewal_ledger', $flow['__columnKey']);
        $this->assertNotEmpty($flow['data']['nodes']);
    }

    // ---------- 2 / 3. 数据源 ----------

    public function test_missing_default_form_is_picked_by_slot_match(): void
    {
        $out = $this->patcher()->apply($this->system(), [[
            'op' => 'regenerate_data_flow', 'flowCode' => 'cert_expiry_alert', 'name' => '证书到期预警',
        ]]);

        $this->assertTrue($out['validation']->passed(), implode("\n", self::errors($out)));
        $flow = $out['blueprint']->dataFlows()[0];
        $this->assertSame('frm_cert_ledger', $flow['__columnKey']);
        $this->assertSame('证书到期预警', $flow['name']);
        $this->assertSame('valid_until', $flow['slots']['due']['code']);
        $this->assertSame('holder_name', $flow['slots']['user']['code'], '「持证人」按名字包含对上「持证人员姓名」，不挑关联项「持证人员」');
        $codes = array_column($out['notes'], 'code');
        $this->assertContains('modify.data_flow_source_picked', $codes);
        $this->assertContains('modify.data_flow_slots_matched', $codes);
        $this->assertTrue(DataFlowBuilder::validate($flow['data'], '证书到期预警')->passed());
    }

    public function test_empty_form_key_from_model_is_treated_as_not_given(): void
    {
        $out = $this->patcher()->apply($this->system(), [[
            'op' => 'regenerate_data_flow', 'flowCode' => 'cert_expiry_alert', 'formKey' => '', 'name' => '证书到期预警',
        ]]);

        $this->assertTrue($out['validation']->passed(), implode("\n", self::errors($out)));
        $this->assertSame('frm_cert_ledger', $out['blueprint']->dataFlows()[0]['__columnKey']);
    }

    public function test_no_matching_source_gives_plain_reason_with_choices(): void
    {
        $bp = $this->blueprint([
            'frm_training' => ['安全培训记录', [self::f(1, 'topic', '培训主题'), self::f(2, 'train_date', '培训日期', 'date_time')]],
            'frm_renewal_ledger' => ['复审换证办理台账', self::renewalLedger()],
        ]);

        $out = $this->patcher()->apply($bp, [['op' => 'regenerate_data_flow', 'flowCode' => 'cert_expiry_alert', 'name' => '证书到期预警']]);

        $this->assertFalse($out['validation']->passed());
        $message = self::errors($out)[0];
        $this->assertStringContainsString('报表「证书到期预警」没找到数据来源表单', $message);
        $this->assertStringContainsString('特种作业人员资质台账', $message);
        $this->assertStringContainsString('请告诉我用哪张表', $message);
        $this->assertStringContainsString('复审换证办理台账', $message);
        $this->assertStringNotContainsString('栏目', $message);
        $this->assertStringNotContainsString('  ', $message);
        $this->assertStringContainsString('formKey', self::hints($out)[0]);
        $this->assertSame([], $out['blueprint']->dataFlows());

        // 「没做到」的人话
        $stuck = ModifyService::stuckLines($out['validation'], $bp);
        $this->assertStringContainsString('没找到数据来源表单', $stuck[0]);
    }

    public function test_two_equally_good_sources_are_not_guessed(): void
    {
        $bp = $this->blueprint([
            'frm_a' => ['特种作业操作证台账', self::certLedger()],
            'frm_b' => ['外来人员持证登记', self::certLedger()],
        ]);

        $out = $this->patcher()->apply($bp, [['op' => 'regenerate_data_flow', 'flowCode' => 'cert_expiry_alert']]);

        $this->assertFalse($out['validation']->passed());
        $this->assertStringContainsString('好几张表都对得上', self::errors($out)[0]);
        $this->assertStringContainsString('外来人员持证登记', self::errors($out)[0]);
    }

    public function test_unknown_given_form_key_falls_back_to_slot_match(): void
    {
        $out = $this->patcher()->apply($this->system(), [[
            'op' => 'regenerate_data_flow', 'flowCode' => 'cert_expiry_alert', 'formKey' => 'frm_qualification_cert',
        ]]);

        $this->assertTrue($out['validation']->passed(), implode("\n", self::errors($out)));
        $this->assertSame('frm_cert_ledger', $out['blueprint']->dataFlows()[0]['__columnKey']);
    }

    // ---------- 4. notes 进驳回原因 ----------

    public function test_rejection_names_the_missing_items_and_lists_fields_for_repair(): void
    {
        $out = $this->patcher()->apply($this->system(), [[
            'op' => 'regenerate_data_flow', 'flowCode' => 'hazard_overdue_alert', 'formKey' => 'frm_renewal_ledger', 'name' => '隐患整改超期预警',
        ]]);

        $this->assertFalse($out['validation']->passed());
        $message = self::errors($out)[0];
        $this->assertStringContainsString('报表「隐患整改超期预警」在表单「复审换证办理台账」上建不出来', $message);
        $this->assertStringContainsString('「隐患等级」', $message);
        $this->assertStringContainsString('「整改责任部门」', $message);
        $this->assertStringNotContainsString('展开不出图', $message);

        $hint = self::hints($out)[0];
        $this->assertStringContainsString('fld_1', $hint);
        $this->assertStringContainsString('slotFieldKeys', $hint);
        $this->assertStringContainsString('level=隐患等级', $hint);

        $repair = $out['validation']->toRepairInstruction();
        $this->assertStringContainsString('「隐患等级」', $repair);
        $this->assertStringContainsString('fld_', $repair);

        $stuck = ModifyService::stuckLines($out['validation'], $this->system());
        $this->assertStringContainsString('「隐患等级」', $stuck[0]);
        $this->assertStringNotContainsString('fld_', $stuck[0]);
    }

    public function test_empty_form_key_on_field_ops_is_explained(): void
    {
        $out = $this->patcher()->apply($this->system(), [['op' => 'update_field', 'formKey' => '', 'fieldId' => 'fld_1', 'set' => ['required' => true]]]);

        $message = self::errors($out)[0];
        $this->assertStringContainsString('没说是哪张单据', $message);
        $this->assertStringNotContainsString('栏目', $message);
        $this->assertStringContainsString('frm_cert_ledger「特种作业操作证台账」', self::hints($out)[0]);

        $out = $this->patcher()->apply($this->system(), [['op' => 'add_field', 'formKey' => 'frm_nope', 'field' => ['label' => 'x', 'type' => 'input_text']]]);
        $this->assertStringContainsString('在这套系统里找不到', self::errors($out)[0]);
    }

    // ---------- 5. 说话层 ----------

    public function test_plain_reply_keeps_failure_lines_from_saying_menu(): void
    {
        $text = "这次实际改了：\n1. 在栏目「数据分析」下加了看板\n\n没做到的：\n- 没做成（连着两次都卡在这里）：栏目 frm_x 不存在。\n- 栏目树里找不到这张表";
        $out = PlainReply::rewrite($text)['text'];

        $this->assertStringContainsString('在菜单「数据分析」下加了看板', $out, '正常展示的句子照旧');
        $this->assertStringNotContainsString('菜单不存在', $out);
        $this->assertStringNotContainsString('菜单 不存在', $out);
        $this->assertStringContainsString('单据', explode("\n", $out)[4]);
        $this->assertStringContainsString('目录里找不到', $out);
        $this->assertStringNotContainsString('栏目', $out);
    }

    public function test_plain_reply_untouched_when_no_failure(): void
    {
        $this->assertSame('菜单目录里新增了菜单「巡检」', PlainReply::rewrite('栏目树里新增了栏目「巡检」')['text']);
    }

    public function test_plain_reply_respects_user_word_in_failure_lines(): void
    {
        $out = PlainReply::rewrite('没做成：栏目「巡检」不存在', '把巡检栏目挪一下')['text'];
        $this->assertStringContainsString('栏目「巡检」', $out);
    }

    // ---------- 6. 语音输入 ----------

    public function test_update_field_can_turn_on_voice_input(): void
    {
        $out = $this->patcher()->apply($this->system(), [
            ['op' => 'update_field', 'formKey' => 'frm_cert_ledger', 'fieldId' => 'fld_10', 'set' => ['voiceInput' => true]],
            ['op' => 'update_field', 'formKey' => 'frm_cert_ledger', 'fieldId' => 'fld_1', 'set' => ['语音输入' => '开']],
        ]);

        $this->assertTrue($out['validation']->passed(), implode("\n", self::errors($out)));
        $fields = $out['blueprint']->fields('frm_cert_ledger');
        $this->assertTrue($fields[9]['specialSettings']['voiceInput']);
        $this->assertTrue($fields[0]['specialSettings']['voiceInput']);
        $this->assertStringContainsString('开了语音输入', implode("\n", array_column($out['notes'], 'message')));

        $off = $this->patcher()->apply($out['blueprint'], [['op' => 'update_field', 'formKey' => 'frm_cert_ledger', 'fieldId' => 'fld_10', 'set' => ['voiceInput' => false]]]);
        $this->assertFalse($off['blueprint']->fields('frm_cert_ledger')[9]['specialSettings']['voiceInput']);
    }

    public function test_voice_input_on_non_text_field_is_explained(): void
    {
        $out = $this->patcher()->apply($this->system(), [['op' => 'update_field', 'formKey' => 'frm_cert_ledger', 'fieldId' => 'fld_7', 'set' => ['voiceInput' => true]]]);

        $this->assertFalse($out['validation']->passed());
        $this->assertStringContainsString('只能给单行文字、多行文字的项开', self::errors($out)[0]);
        $this->assertStringNotContainsString('平台不支持', self::errors($out)[0]);

        // 同一句里还有别的改动：别的照做，语音这一项说明没开
        $mixed = $this->patcher()->apply($this->system(), [['op' => 'update_field', 'formKey' => 'frm_cert_ledger', 'fieldId' => 'fld_7', 'set' => ['voiceInput' => true, 'required' => true]]]);
        $this->assertTrue($mixed['validation']->passed());
        $this->assertTrue($mixed['blueprint']->fields('frm_cert_ledger')[6]['required']);
        $this->assertArrayNotHasKey('voiceInput', $mixed['blueprint']->fields('frm_cert_ledger')[6]['specialSettings']);
        $this->assertContains('modify.voice_input_type', array_column($mixed['notes'], 'code'));
    }

    public function test_add_field_with_voice_input(): void
    {
        $out = $this->patcher()->apply($this->system(), [['op' => 'add_field', 'formKey' => 'frm_cert_ledger', 'field' => ['label' => '现场情况说明', 'type' => 'textarea', 'voiceInput' => true]]]);

        $this->assertTrue($out['validation']->passed(), implode("\n", self::errors($out)));
        $added = array_values(array_filter($out['blueprint']->fields('frm_cert_ledger'), static fn (array $f): bool => $f['label'] === '现场情况说明'))[0];
        $this->assertTrue($added['specialSettings']['voiceInput']);
    }

    public function test_field_normalizer_passes_voice_input_only_for_text(): void
    {
        $out = (new FieldNormalizer)->normalize([
            ['key' => 'a', 'label' => '描述', 'type' => 'input_text', 'specialSettings' => ['voiceInput' => true]],
            ['key' => 'b', 'label' => '数量', 'type' => 'number', 'voiceInput' => true],
            ['key' => 'c', 'label' => '备注', 'type' => 'textarea'],
        ]);

        $this->assertTrue($out['fields'][0]['specialSettings']['voiceInput']);
        $this->assertArrayNotHasKey('voiceInput', $out['fields'][1]['specialSettings']);
        $this->assertArrayNotHasKey('voiceInput', $out['fields'][2]['specialSettings']);
        $this->assertContains('field.voice_input.type', array_column($out['notes'], 'code'));
    }

    public function test_designer_only_settings_are_not_called_unsupported(): void
    {
        $out = $this->patcher()->apply($this->system(), [['op' => 'update_field', 'formKey' => 'frm_cert_ledger', 'fieldId' => 'fld_1', 'set' => ['placeholder' => '请输入证书编号']]]);
        $message = self::errors($out)[0];
        $this->assertStringContainsString('字段「证书编号」的「提示文字」', $message);
        $this->assertStringContainsString('表单设计器里有', $message);
        $this->assertStringContainsString('提示文字', $message);
        $this->assertStringNotContainsString('平台不支持', $message);
        $this->assertStringContainsString(BlueprintPatcher::UNSUPPORTED_MARK, $message);

        $out = $this->patcher()->apply($this->system(), [['op' => 'update_field', 'formKey' => 'frm_cert_ledger', 'fieldId' => 'fld_8', 'set' => ['collapsible' => true]]]);
        $this->assertStringContainsString('平台不支持', self::errors($out)[0]);
        $this->assertStringContainsString('voiceInput', self::hints($out)[0]);
    }
}
