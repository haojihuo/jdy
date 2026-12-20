<?php

namespace Tests\Unit;

use App\Domain\Generation\Artifacts\ApprovalFlowBuilder;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Artifacts\PrintTemplateBuilder;
use PHPUnit\Framework\TestCase;

/**
 * 骨架展开的契约测试。
 *
 * 断言的都是「漏了不报错、导进去才炸」的细节：审批流的兜底分支、
 * 打印网格的合并子格占位、子表列的 subformFieldId。
 */
class PatternBuilderTest extends TestCase
{
    private function fields(): array
    {
        return [
            ['id' => 'fld_1', 'code' => 'contract_no', 'label' => '合同编号', 'type' => 'serial_number', 'parentId' => null],
            ['id' => 'fld_2', 'code' => 'customer', 'label' => '客户', 'type' => 'select_data', 'parentId' => null],
            ['id' => 'fld_3', 'code' => 'amount', 'label' => '合同金额', 'type' => 'number', 'parentId' => null,
                'specialSettings' => ['precision' => 2, 'showThousandsSeparator' => true]],
            ['id' => 'fld_4', 'code' => 'qty', 'label' => '数量', 'type' => 'number', 'parentId' => null,
                'specialSettings' => ['precision' => 0]],
            ['id' => 'fld_5', 'code' => 'owner', 'label' => '负责人', 'type' => 'member_picker', 'parentId' => null],
            ['id' => 'fld_6', 'code' => 'remark', 'label' => '备注', 'type' => 'textarea', 'parentId' => null],
            ['id' => 'fld_7', 'code' => 'items', 'label' => '合同明细', 'type' => 'subform', 'parentId' => null],
            ['id' => 'fld_8', 'code' => 'product', 'label' => '产品', 'type' => 'input_text', 'parentId' => 'fld_7'],
            ['id' => 'fld_9', 'code' => 'line_qty', 'label' => '数量', 'type' => 'number', 'parentId' => 'fld_7'],
            ['id' => 'fld_10', 'code' => 'line_price', 'label' => '单价', 'type' => 'number', 'parentId' => 'fld_7'],
        ];
    }

    private function approval(string $code, array $params = []): array
    {
        $pattern = (new PatternCatalog)->approval($code);
        $this->assertNotNull($pattern, "pattern {$code} must exist");

        return (new ApprovalFlowBuilder)->build($pattern, $params, $this->fields(), '销售合同');
    }

    private function print(string $code, array $params = [], ?array $fields = null): array
    {
        $pattern = (new PatternCatalog)->print($code);
        $this->assertNotNull($pattern, "pattern {$code} must exist");

        return (new PrintTemplateBuilder)->build($pattern, $params, $fields ?? $this->fields(), '销售合同');
    }

    // ---------- 审批流 ----------

    public function test_a_single_level_flow_emits_one_approval_node_with_every_required_key(): void
    {
        $flow = $this->approval('single_approver')['flow'];

        $this->assertCount(1, $flow['nodes']);
        $node = $flow['nodes'][0];

        $this->assertSame('approval', $node['type']);
        // SourceConfig 的键必须给全，缺键会让设计器的条件面板白屏
        foreach (['mode', 'members', 'roles', 'memberFieldId', 'memberFieldLabel', 'memberFieldMulti', 'deptLeaderLevel', 'strategy'] as $key) {
            $this->assertArrayHasKey($key, $node['approver'], "approver.{$key}");
        }
        foreach (['id', 'type', 'name', 'approver', 'cc', 'fields', 'buttons', 'advanced', 'signature'] as $key) {
            $this->assertArrayHasKey($key, $node, "node.{$key}");
        }

        $this->assertSame('deptLeader', $node['approver']['mode']);
        $this->assertSame(1, $node['approver']['deptLeaderLevel']);
        $this->assertSame('skip', $node['advanced']['emptyPolicy']);
        $this->assertSame('before_approve', $flow['settings']['revokeRule']);
    }

    public function test_each_level_of_a_multi_level_flow_gets_its_own_dept_leader_level(): void
    {
        $nodes = $this->approval('two_level')['flow']['nodes'];

        $this->assertCount(2, $nodes);
        $this->assertSame(1, $nodes[0]['approver']['deptLeaderLevel']);
        // 第二级必须真的是第二层主管，否则两级审批会把同一个人叫两遍
        $this->assertSame(2, $nodes[1]['approver']['deptLeaderLevel']);
    }

    public function test_the_role_mode_is_never_emitted(): void
    {
        // 平台没实现按角色取审批人，启用时会被直接拒掉
        foreach (array_keys((new PatternCatalog)->approvalPatterns()) as $code) {
            $json = json_encode($this->approval($code, ['thresholds' => [10000, 50000]])['flow']);

            $this->assertStringNotContainsString('"mode":"role"', (string) $json, $code);
        }
    }

    public function test_every_builtin_pattern_passes_its_own_validation(): void
    {
        foreach (array_keys((new PatternCatalog)->approvalPatterns()) as $code) {
            $flow = $this->approval($code, ['thresholds' => [10000, 50000], 'amountFieldKey' => 'amount'])['flow'];
            $result = ApprovalFlowBuilder::validate($flow, '销售合同');

            $this->assertTrue($result->passed(), $code.': '.json_encode(array_map(
                static fn ($i): string => $i->message,
                $result->errors(),
            ), JSON_UNESCAPED_UNICODE));
        }
    }

    public function test_a_threshold_flow_gets_exactly_one_default_branch(): void
    {
        $flow = $this->approval('amount_threshold', [
            'amountFieldKey' => 'amount',
            'thresholds' => [50000, 10000],
        ])['flow'];

        $condition = null;

        foreach ($flow['nodes'] as $node) {
            if ($node['type'] === 'condition') {
                $condition = $node;
            }
        }

        $this->assertNotNull($condition);
        $this->assertCount(3, $condition['branches']);

        $defaults = array_filter($condition['branches'], static fn (array $b): bool => $b['isDefault']);

        // 没有兜底分支时运行时会抛 InvalidArgumentException
        $this->assertCount(1, $defaults);
        $this->assertSame([], array_values($defaults)[0]['condition']['rules']);

        // priority 升序，兜底在最后
        $this->assertSame([1, 2, 3], array_column($condition['branches'], 'priority'));
        $this->assertTrue($condition['branches'][2]['isDefault']);
    }

    public function test_thresholds_are_sorted_so_the_larger_amount_branch_is_evaluated_first(): void
    {
        // 模型给的顺序是乱的：thresholdIndex 0 必须是较小值，否则大额单据会命中中额分支
        $flow = $this->approval('amount_threshold', [
            'amountFieldKey' => 'amount',
            'thresholds' => [200000, 50000],
        ])['flow'];

        $branches = $flow['nodes'][1]['branches'];

        $this->assertSame('200000', $branches[0]['condition']['rules'][0]['value']);
        $this->assertSame('50000', $branches[1]['condition']['rules'][0]['value']);
        $this->assertCount(2, $branches[0]['children']);
        $this->assertCount(1, $branches[1]['children']);
    }

    public function test_condition_rules_reference_the_field_id_not_the_code(): void
    {
        $flow = $this->approval('amount_threshold', [
            'amountFieldKey' => 'amount',
            'thresholds' => [10000, 50000],
        ])['flow'];

        $rule = $flow['nodes'][1]['branches'][0]['condition']['rules'][0];

        $this->assertSame('fld_3', $rule['fieldId']);
        $this->assertSame('合同金额', $rule['fieldLabel']);
        $this->assertSame('number', $rule['fieldType']);
        $this->assertFalse($rule['isSubfield']);
        $this->assertSame('gte', $rule['operator']);
        $this->assertSame('', $rule['value2']);
    }

    public function test_a_missing_amount_field_degrades_to_a_serial_flow(): void
    {
        $fieldsWithoutNumbers = array_values(array_filter(
            $this->fields(),
            static fn (array $f): bool => $f['type'] !== 'number',
        ));

        $pattern = (new PatternCatalog)->approval('amount_threshold');
        $outcome = (new ApprovalFlowBuilder)->build(
            $pattern,
            ['thresholds' => [10000, 50000]],
            $fieldsWithoutNumbers,
            '销售合同',
        );

        // 条件节点被丢掉，前面那级审批还在
        $this->assertSame(['approval'], array_column($outcome['flow']['nodes'], 'type'));
        $this->assertContains('approval.threshold_flattened', array_column($outcome['notes'], 'code'));
        $this->assertTrue(ApprovalFlowBuilder::validate($outcome['flow'], '销售合同')->passed());
    }

    public function test_thresholds_without_values_drop_the_condition_node(): void
    {
        $outcome = $this->approval('amount_threshold', ['amountFieldKey' => 'amount']);

        $this->assertSame(['approval'], array_column($outcome['flow']['nodes'], 'type'));
        $this->assertContains('approval.threshold_no_branches', array_column($outcome['notes'], 'code'));
    }

    public function test_a_member_field_approver_points_at_the_forms_member_field(): void
    {
        $flow = $this->approval('owner_then_leader', ['memberFieldKey' => 'owner'])['flow'];
        $approver = $flow['nodes'][0]['approver'];

        $this->assertSame('memberField', $approver['mode']);
        $this->assertSame('fld_5', $approver['memberFieldId']);
        $this->assertSame('负责人', $approver['memberFieldLabel']);
        $this->assertFalse($approver['memberFieldMulti']);
        $this->assertSame('any', $approver['strategy']);
    }

    public function test_a_form_without_a_member_field_falls_back_to_the_dept_leader(): void
    {
        $fieldsWithoutMembers = array_values(array_filter(
            $this->fields(),
            static fn (array $f): bool => $f['type'] !== 'member_picker',
        ));

        $pattern = (new PatternCatalog)->approval('owner_then_leader');
        $outcome = (new ApprovalFlowBuilder)->build($pattern, [], $fieldsWithoutMembers, '销售合同');

        $this->assertSame('deptLeader', $outcome['flow']['nodes'][0]['approver']['mode']);
        $this->assertContains('approval.member_field_fallback', array_column($outcome['notes'], 'code'));
        $this->assertTrue(ApprovalFlowBuilder::validate($outcome['flow'], '销售合同')->passed());
    }

    public function test_validation_catches_a_missing_default_branch(): void
    {
        $result = ApprovalFlowBuilder::validate([
            'nodes' => [[
                'id' => 'c1', 'type' => 'condition', 'name' => '条件',
                'branches' => [[
                    'id' => 'b1', 'name' => '大额', 'priority' => 1, 'isDefault' => false,
                    'condition' => ['logic' => 'all', 'rules' => [['fieldId' => 'fld_3']]],
                    'children' => [],
                ]],
            ]],
        ], '销售合同');

        $this->assertFalse($result->passed());
        $this->assertContains('approval.default_branch', array_map(
            static fn ($i): string => $i->code,
            $result->errors(),
        ));
    }

    public function test_validation_rejects_an_empty_flow(): void
    {
        $this->assertFalse(ApprovalFlowBuilder::validate(['nodes' => []], '销售合同')->passed());
    }

    // ---------- 打印模板 ----------

    public function test_a_standard_document_lays_out_a_title_header_detail_and_signatures(): void
    {
        $data = $this->print('standard_document', [
            'titleText' => '销售合同',
            'headerFieldKeys' => ['contract_no', 'amount', 'owner'],
            'subformFieldKey' => 'items',
            'subformColumnKeys' => ['product', 'line_qty', 'line_price'],
            'footerFieldKeys' => ['remark'],
        ])['data'];

        $this->assertSame('销售合同', $data['cells'][0][0]['value']);
        $this->assertTrue($data['cells'][0][0]['style']['bold']);
        $this->assertSame(count($data['cells']), count($data['rowHeights']));

        foreach ($data['cells'] as $row) {
            $this->assertCount(count($data['colWidths']), $row);
        }

        // 页边距是毫米，列宽是像素
        $this->assertSame(19.1, $data['paper']['margins']['top']);
        $this->assertSame([90, 150, 90, 150], $data['colWidths']);
        $this->assertTrue(PrintTemplateBuilder::validate($data, '销售合同')->passed());
    }

    public function test_a_merged_title_marks_both_the_anchor_and_the_swallowed_cells(): void
    {
        $data = $this->print('standard_document', ['titleText' => '销售合同'])['data'];

        $this->assertSame(['r1' => 0, 'c1' => 0, 'r2' => 0, 'c2' => 3], $data['merges'][0]);
        $this->assertSame(['rows' => 1, 'cols' => 4], $data['cells'][0][0]['merge']);

        // 子格必须占位，否则预览会把右边的内容挤到最左
        for ($c = 1; $c <= 3; $c++) {
            $this->assertSame(['parent' => '0:0'], $data['cells'][0][$c]['merge']);
            $this->assertSame('', $data['cells'][0][$c]['value']);
        }
    }

    public function test_header_fields_become_label_value_pairs_bound_by_field_code(): void
    {
        $data = $this->print('standard_document', [
            'headerFieldKeys' => ['contract_no', 'amount'],
        ])['data'];

        $row = $data['cells'][1];

        $this->assertSame('合同编号', $row[0]['value']);
        $this->assertNull($row[0]['binding']);
        $this->assertSame('{{合同编号}}', $row[1]['value']);
        $this->assertSame([
            'type' => 'field',
            'fieldCode' => 'contract_no',
            'fieldLabel' => '合同编号',
            'fieldType' => 'serial_number',
        ], $row[1]['binding']);
        $this->assertSame('amount', $row[3]['binding']['fieldCode']);
    }

    public function test_the_detail_table_lives_in_a_subform_region_anchored_to_blank_rows(): void
    {
        $data = $this->print('standard_document', [
            'headerFieldKeys' => ['contract_no', 'amount'],
            'subformFieldKey' => 'items',
            'subformColumnKeys' => ['product', 'line_qty', 'line_price'],
        ])['data'];

        $this->assertCount(1, $data['subformRegions']);
        $region = $data['subformRegions'][0];

        $this->assertSame('fld_7', $region['tables'][0]['subformFieldId']);
        $this->assertSame('items', $region['tables'][0]['subformFieldCode']);
        $this->assertTrue($region['tables'][0]['isPrimary']);
        $this->assertSame(2, $region['spanRows']);
        $this->assertSame(3, $region['spanCols']);

        // 锚点行必须落在主网格的空行上
        $anchor = $region['anchorRow'];
        $this->assertLessThan(count($data['cells']), $anchor + $region['spanRows']);
        $this->assertSame('', $data['cells'][$anchor][0]['value']);

        // 表头一行 + 数据样板一行
        $this->assertCount(2, $region['cells']);
        $this->assertSame(['产品', '数量', '单价'], array_column($region['cells'][0], 'value'));

        // 每个子表列的绑定都要带 subformFieldId，否则渲染时会去主表找这个 code
        foreach ($region['cells'][1] as $cell) {
            $this->assertSame('fld_7', $cell['binding']['subformFieldId']);
        }
        $this->assertSame('product', $region['cells'][1][0]['binding']['fieldCode']);
    }

    public function test_a_form_without_a_subform_skips_the_detail_block(): void
    {
        $flat = array_values(array_filter(
            $this->fields(),
            static fn (array $f): bool => $f['type'] !== 'subform' && ($f['parentId'] ?? null) === null,
        ));

        $outcome = $this->print('standard_document', ['subformFieldKey' => 'items'], $flat);

        $this->assertArrayNotHasKey('subformRegions', $outcome['data']);
        $this->assertContains('print.subform_missing', array_column($outcome['notes'], 'code'));
        $this->assertTrue(PrintTemplateBuilder::validate($outcome['data'], '销售合同')->passed());
    }

    public function test_unknown_field_keys_are_reported_and_skipped(): void
    {
        $outcome = $this->print('simple_record', [
            'headerFieldKeys' => ['contract_no', 'does_not_exist'],
        ]);

        $this->assertContains('print.field_missing', array_column($outcome['notes'], 'code'));

        $codes = [];

        foreach ($outcome['data']['cells'] as $row) {
            foreach ($row as $cell) {
                if (($cell['binding']['fieldCode'] ?? null) !== null) {
                    $codes[] = $cell['binding']['fieldCode'];
                }
            }
        }

        $this->assertSame(['contract_no'], $codes);
    }

    public function test_all_bad_field_keys_degrade_to_the_forms_first_fields(): void
    {
        $outcome = $this->print('simple_record', ['headerFieldKeys' => ['nope', 'nada']]);

        $codes = [];

        foreach ($outcome['data']['cells'] as $row) {
            foreach ($row as $cell) {
                if (($cell['binding']['fieldCode'] ?? null) !== null) {
                    $codes[] = $cell['binding']['fieldCode'];
                }
            }
        }

        // 宁可退化成前几个字段，也不要交一份空模板
        $this->assertNotSame([], $codes);
        $this->assertContains('contract_no', $codes);
    }

    public function test_subform_columns_never_leak_into_the_main_grid(): void
    {
        $data = $this->print('simple_record', [
            'headerFieldKeys' => ['contract_no', 'product', 'line_qty'],
        ])['data'];

        // 只看主网格：W3 起「档案」版式遇到有明细的单据会自动补一张明细表格（在 subformRegions 里，那是明细该在的地方）
        $json = (string) json_encode($data['cells'], JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString('"fieldCode":"product"', $json);
        $this->assertStringNotContainsString('"fieldCode":"line_qty"', $json);
        $this->assertSame('items', $data['subformRegions'][0]['tables'][0]['subformFieldCode'] ?? null);
    }

    public function test_a_label_pattern_uses_its_own_paper_and_print_purpose(): void
    {
        $data = $this->print('detail_label', ['headerFieldKeys' => ['contract_no', 'amount']])['data'];

        $this->assertSame('A5', $data['paper']['type']);
        $this->assertSame('landscape', $data['paper']['orientation']);
        $this->assertSame('detail_label', $data['printOptions']['printPurpose']);
        $this->assertSame('fixed', $data['printOptions']['heightMode']);
        // 两列版面一行只放一对
        $this->assertCount(2, $data['cells'][1]);
    }

    public function test_every_builtin_print_pattern_produces_a_valid_grid(): void
    {
        foreach (array_keys((new PatternCatalog)->printPatterns()) as $code) {
            $data = $this->print($code, [
                'headerFieldKeys' => ['contract_no', 'amount', 'owner'],
                'subformFieldKey' => 'items',
                'subformColumnKeys' => ['product', 'line_qty'],
                'footerFieldKeys' => ['remark'],
            ])['data'];

            $result = PrintTemplateBuilder::validate($data, '销售合同');

            $this->assertTrue($result->passed(), $code.': '.json_encode(array_map(
                static fn ($i): string => $i->message,
                $result->errors(),
            ), JSON_UNESCAPED_UNICODE));

            foreach ($data['cells'] as $r => $row) {
                $this->assertCount(count($data['colWidths']), $row, "{$code} row {$r}");
            }
        }
    }

    public function test_validation_catches_a_merge_that_runs_off_the_grid(): void
    {
        $result = PrintTemplateBuilder::validate([
            'cells' => [[['value' => 'x']]],
            'colWidths' => [80],
            'merges' => [['r1' => 0, 'c1' => 0, 'r2' => 0, 'c2' => 5]],
        ], '销售合同');

        $this->assertFalse($result->passed());
        $this->assertSame('print.merge_out_of_range', $result->errors()[0]->code);
    }

    public function test_validation_catches_a_subform_anchor_past_the_last_row(): void
    {
        $result = PrintTemplateBuilder::validate([
            'cells' => [[['value' => 'x']]],
            'colWidths' => [80],
            'merges' => [],
            'subformRegions' => [['anchorRow' => 5, 'spanRows' => 2]],
        ], '销售合同');

        $this->assertFalse($result->passed());
        $this->assertSame('print.subform_anchor', $result->errors()[0]->code);
    }

    // ---------- 照纸描的 grid 积木 ----------

    private function gridPattern(array $rows, array $extra = []): array
    {
        return ['code' => 'exact', 'name' => '描版', 'skeleton' => array_replace([
            'colsMm' => [25.4, 50.8, 25.4],
            'blocks' => [['type' => 'grid', 'rows' => $rows]],
        ], $extra)];
    }

    public function test_grid_converts_millimetres_to_pixels_at_96dpi(): void
    {
        $outcome = (new PrintTemplateBuilder)->build($this->gridPattern([
            ['heightMm' => 10, 'cells' => [['text' => 'a'], ['text' => 'b'], ['text' => 'c']]],
        ]), [], $this->fields(), '销售合同');

        // 25.4mm 正好一英寸 = 96px
        $this->assertSame([96, 192, 96], $outcome['data']['colWidths']);
        $this->assertSame([38], $outcome['data']['rowHeights']);
    }

    public function test_grid_cells_flow_around_cells_merged_from_the_row_above(): void
    {
        $outcome = (new PrintTemplateBuilder)->build($this->gridPattern([
            ['heightMm' => 10, 'cells' => [['text' => '左', 'rowspan' => 2], ['text' => '右上', 'colspan' => 2]]],
            ['heightMm' => 10, 'cells' => [['text' => '右下 1'], ['text' => '右下 2']]],
        ]), [], $this->fields(), '销售合同');

        $cells = $outcome['data']['cells'];

        $this->assertSame('左', $cells[0][0]['value']);
        $this->assertSame(['rows' => 2, 'cols' => 1], $cells[0][0]['merge']);
        $this->assertSame(['rows' => 1, 'cols' => 2], $cells[0][1]['merge']);
        $this->assertSame(['parent' => '0:1'], $cells[0][2]['merge']);
        // 第二行第 0 列被上面吃掉了，第一个格子要落到第 1 列
        $this->assertSame(['parent' => '0:0'], $cells[1][0]['merge']);
        $this->assertSame('右下 1', $cells[1][1]['value']);
        $this->assertSame('右下 2', $cells[1][2]['value']);
        $this->assertTrue(PrintTemplateBuilder::validate($outcome['data'], '销售合同')->passed());
    }

    public function test_grid_text_tokens_resolve_to_the_forms_own_label_or_vanish(): void
    {
        $outcome = (new PrintTemplateBuilder)->build($this->gridPattern([
            ['heightMm' => 10, 'cells' => [[
                'text' => "负责人：{{slot:owner|管理责任人|负责人}}\n编号：{{设备编号}}\n金额：{{amount}}",
                'colspan' => 3,
            ]]],
        ]), ['slotFieldKeys' => ['owner' => 'owner']], $this->fields(), '销售合同');

        // slot 映射到 owner → 用它当前的标签；设备编号不存在 → 留空；amount 按 code 也认
        $this->assertSame("负责人：{{负责人}}\n编号：\n金额：{{合同金额}}", $outcome['data']['cells'][0][0]['value']);
        $this->assertNull($outcome['data']['cells'][0][0]['binding']);
    }

    public function test_grid_slot_cells_bind_the_field_and_honour_aliases(): void
    {
        $outcome = (new PrintTemplateBuilder)->build($this->gridPattern([
            ['heightMm' => 10, 'cells' => [
                ['slot' => 'who', 'label' => '责任人', 'aliases' => ['负责人']],
                ['slot' => 'nothing', 'label' => '不存在', 'fallback' => '手填', 'colspan' => 2],
            ]],
        ]), [], $this->fields(), '销售合同');

        $cells = $outcome['data']['cells'][0];

        $this->assertSame('owner', $cells[0]['binding']['fieldCode']);
        $this->assertSame('{{负责人}}', $cells[0]['value']);
        $this->assertNull($cells[1]['binding']);
        $this->assertSame('手填', $cells[1]['value']);
        $this->assertContains('print.slot_unmapped', array_column($outcome['notes'], 'code'));
    }

    public function test_grid_checkbox_prints_the_value_when_bound_and_boxes_when_not(): void
    {
        $spec = fn (string $label): array => ['heightMm' => 10, 'cells' => [[
            'checkbox' => ['slot' => 'level', 'label' => $label, 'prefix' => '等级：', 'options' => ['一级', '二级', '三级', '四级'], 'perLine' => 2],
            'colspan' => 3,
        ]]];

        $bound = (new PrintTemplateBuilder)->build($this->gridPattern([$spec('客户')]), [], $this->fields(), '销售合同');
        $blank = (new PrintTemplateBuilder)->build($this->gridPattern([$spec('危险源等级')]), [], $this->fields(), '销售合同');

        $this->assertSame('等级：{{客户}}', $bound['data']['cells'][0][0]['value']);
        $this->assertSame("等级：□一级  □二级\n□三级  □四级", $blank['data']['cells'][0][0]['value']);
    }

    public function test_grid_styles_are_whitelisted_and_borders_can_be_turned_on_for_the_whole_sheet(): void
    {
        $outcome = (new PrintTemplateBuilder)->build($this->gridPattern([
            ['heightMm' => 10, 'cells' => [[
                'text' => '诱发事故',
                'colspan' => 3,
                'style' => ['fontSize' => '22', 'color' => '#FF0000', 'bold' => 1, 'align' => 'center', 'position' => 'absolute'],
            ]]],
        ], ['borders' => 'all']), [], $this->fields(), '销售合同');

        $style = $outcome['data']['cells'][0][0]['style'];

        $this->assertSame(22, $style['fontSize']);
        $this->assertSame('#FF0000', $style['color']);
        $this->assertTrue($style['bold']);
        $this->assertArrayNotHasKey('position', $style);
        $this->assertSame(['top' => true, 'right' => true, 'bottom' => true, 'left' => true], $style['border']);
        // 被合并吃掉的格子也带框，设计器按格画线，少一格就断一段
        $this->assertSame(['top' => true, 'right' => true, 'bottom' => true, 'left' => true], $outcome['data']['cells'][0][2]['style']['border']);
    }

    public function test_grid_reports_cells_that_do_not_fit_the_columns(): void
    {
        $outcome = (new PrintTemplateBuilder)->build($this->gridPattern([
            ['heightMm' => 10, 'cells' => [['text' => 'a'], ['text' => 'b'], ['text' => 'c'], ['text' => '多出来的']]],
        ]), [], $this->fields(), '销售合同');

        $this->assertContains('print.grid_overflow', array_column($outcome['notes'], 'code'));
        $this->assertCount(3, $outcome['data']['cells'][0]);
    }
}
