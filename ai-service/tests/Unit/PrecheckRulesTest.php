<?php

namespace Tests\Unit;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Precheck\PrecheckIssue;
use App\Domain\Generation\Precheck\PrecheckReport;
use App\Domain\Generation\Precheck\Rules\ApprovalRules;
use App\Domain\Generation\Precheck\Rules\FieldRules;
use App\Domain\Generation\Precheck\Rules\OutlineRules;
use App\Domain\Generation\Precheck\Rules\PrintRules;
use App\Domain\Generation\Precheck\Rules\RelationRules;
use PHPUnit\Framework\TestCase;

/**
 * 五类导入前校验规则。
 *
 * 每个用例的做法都是：拿一份干净的蓝图，只破坏一处，断言恰好被对应的规则抓到。
 * 这样一条规则误伤别的东西时，别的用例会立刻变红。
 */
class PrecheckRulesTest extends TestCase
{
    /** 一份干净可导入的蓝图：一个分组、一张主档表单、一张带子表和审批的流程表单 */
    private function clean(): array
    {
        return [
            'app' => ['name' => '销售管理'],
            'columns' => [
                ['key' => 'grp_sales', 'name' => '销售', 'node_type' => 'group', 'parent_key' => ''],
                ['key' => 'frm_customer', 'name' => '客户档案', 'node_type' => 'form', 'parent_key' => 'grp_sales'],
                ['key' => 'frm_contract', 'name' => '销售合同', 'node_type' => 'flow_form', 'parent_key' => 'grp_sales'],
            ],
            'forms' => [
                'frm_customer' => [
                    'formSchema' => ['title' => '客户档案'],
                    'fieldSchema' => [
                        $this->field('fld_c1', 'customer_name', '客户名称', 'input_text', 1, ['required' => true]),
                        $this->field('fld_c2', 'customer_code', '客户编码', 'serial_number', 2),
                        $this->field('fld_c3', 'phone', '联系电话', 'input_text', 3),
                        $this->field('fld_c4', 'level', '客户等级', 'select', 4, [
                            // 选项存在 specialSettings 里，和设计器一致
                            'specialSettings' => [
                                'options' => [['label' => '战略', 'color' => '#ef4444'], ['label' => '普通', 'color' => '#2080f0']],
                            ],
                        ]),
                    ],
                ],
                'frm_contract' => [
                    'formSchema' => ['title' => '销售合同'],
                    'fieldSchema' => [
                        $this->field('fld_k1', 'contract_no', '合同编号', 'serial_number', 1, ['required' => true]),
                        $this->field('fld_k2', 'customer', '关联客户', 'select_data', 2, [
                            'specialSettings' => [
                                '__targetFormKey' => 'frm_customer',
                                'sourceFormName' => '客户档案',
                                'selectedDisplayFields' => ['客户名称', '客户编码'],
                                'mappingRules' => [[
                                    'id' => 'map_1',
                                    'sourceFieldId' => 'fld_c3',
                                    'sourceDisplayPath' => '联系电话',
                                    'targetFieldId' => 'fld_k3',
                                    'targetFieldLabel' => '联系电话',
                                ]],
                            ],
                        ]),
                        $this->field('fld_k3', 'contact_phone', '联系电话', 'input_text', 3),
                        $this->field('fld_k4', 'amount', '合同金额', 'number', 4, [
                            'specialSettings' => ['precision' => 2, 'showThousandsSeparator' => true],
                        ]),
                        $this->field('fld_k5', 'owner', '负责人', 'member_picker', 5),
                        $this->field('fld_k6', 'items', '合同明细', 'subform', 6),
                        $this->field('fld_k7', 'product', '产品', 'input_text', 7, ['parentId' => 'fld_k6']),
                        $this->field('fld_k8', 'qty', '数量', 'number', 8, ['parentId' => 'fld_k6']),
                    ],
                ],
            ],
            'approval_flows' => [$this->flow()],
            'print_templates' => [$this->template()],
        ];
    }

    private function field(string $id, string $code, string $label, string $type, int $order, array $extra = []): array
    {
        return array_replace([
            'id' => $id,
            'code' => $code,
            'label' => $label,
            'type' => $type,
            'order' => $order,
            'required' => false,
            'parentId' => null,
            'specialSettings' => [],
            'options' => [],
        ], $extra);
    }

    private function flow(): array
    {
        return [
            '__columnKey' => 'frm_contract',
            'form_name' => '销售合同',
            'pattern_code' => 'amount_threshold',
            'params' => [],
            'flow' => [
                'nodes' => [
                    [
                        'id' => 'appr_1', 'type' => 'approval', 'name' => '直属上级审批',
                        'approver' => ['mode' => 'deptLeader', 'deptLeaderLevel' => 1, 'members' => [], 'strategy' => 'all'],
                    ],
                    [
                        'id' => 'cond_1', 'type' => 'condition', 'name' => '按金额分级',
                        'branches' => [
                            [
                                'id' => 'br_1', 'name' => '大额', 'priority' => 1, 'isDefault' => false,
                                'condition' => ['logic' => 'all', 'rules' => [[
                                    'id' => 'rule_1', 'fieldId' => 'fld_k4', 'fieldLabel' => '合同金额',
                                    'fieldType' => 'number', 'isSubfield' => false,
                                    'operator' => 'gte', 'value' => '50000', 'value2' => '',
                                ]]],
                                'children' => [[
                                    'id' => 'appr_2', 'type' => 'approval', 'name' => '负责人确认',
                                    'approver' => ['mode' => 'memberField', 'memberFieldId' => 'fld_k5', 'members' => [], 'strategy' => 'all'],
                                ]],
                            ],
                            [
                                'id' => 'br_2', 'name' => '其它', 'priority' => 2, 'isDefault' => true,
                                'condition' => ['logic' => 'all', 'rules' => []],
                                'children' => [],
                            ],
                        ],
                    ],
                ],
                'settings' => ['revokeRule' => 'before_approve'],
            ],
        ];
    }

    private function template(): array
    {
        $cell = static fn (string $value, ?array $binding = null): array => [
            'value' => $value, 'style' => [], 'merge' => null, 'binding' => $binding,
        ];
        $bind = static fn (string $code, string $label, ?string $subformId = null): array => array_filter([
            'type' => 'field', 'fieldCode' => $code, 'fieldLabel' => $label,
            'fieldType' => 'input_text', 'subformFieldId' => $subformId,
        ]);

        return [
            '__columnKey' => 'frm_contract',
            'form_name' => '销售合同',
            'pattern_code' => 'standard_document',
            'name' => '销售合同打印模板',
            'is_default' => true,
            'params' => [],
            'data' => [
                'cells' => [
                    [$cell('合同编号'), $cell('{{合同编号}}', $bind('contract_no', '合同编号'))],
                    [$cell(''), $cell('')],
                    [$cell(''), $cell('')],
                ],
                'rowHeights' => [28, 28, 28],
                'colWidths' => [90, 150],
                'merges' => [],
                'printOptions' => ['printPurpose' => 'document'],
                'paper' => ['type' => 'A4', 'orientation' => 'portrait', 'margins' => ['top' => 19.1], 'zoom' => 1],
                'subformRegions' => [[
                    'id' => 'sf_1',
                    'tables' => [['subformFieldId' => 'fld_k6', 'subformFieldCode' => 'items', 'subformLabel' => '合同明细', 'isPrimary' => true]],
                    'cells' => [
                        [$cell('产品'), $cell('数量')],
                        [
                            $cell('{{产品}}', $bind('product', '产品', 'fld_k6')),
                            $cell('{{数量}}', $bind('qty', '数量', 'fld_k6')),
                        ],
                    ],
                    'anchorRow' => 1,
                    'anchorCol' => 0,
                    'spanRows' => 2,
                    'spanCols' => 2,
                ]],
            ],
        ];
    }

    /**
     * @param  callable(array): array  $break  破坏这份蓝图的某一处
     */
    private function report(?callable $break = null): PrecheckReport
    {
        $data = $this->clean();

        if ($break !== null) {
            $data = $break($data);
        }

        $blueprint = Blueprint::fromArray($data);
        $report = new PrecheckReport;

        foreach ([new OutlineRules, new FieldRules, new RelationRules, new ApprovalRules, new PrintRules] as $rule) {
            $rule->check($blueprint, $report);
        }

        return $report;
    }

    /** @return array<int, string> */
    private function codes(PrecheckReport $report, bool $errorsOnly = true): array
    {
        $issues = $errorsOnly ? $report->errors() : $report->all();

        return array_map(static fn (PrecheckIssue $i): string => $i->code, $issues);
    }

    private function assertCatches(string $code, callable $break): PrecheckReport
    {
        $report = $this->report($break);

        $this->assertContains($code, $this->codes($report, false), 'expected rule '.$code.' to fire');

        return $report;
    }

    // ---------- 干净蓝图 ----------

    public function test_a_clean_blueprint_passes_with_no_errors(): void
    {
        $report = $this->report();

        $this->assertTrue($report->passed(), 'unexpected errors: '.json_encode(
            array_map(static fn (PrecheckIssue $i): string => $i->message, $report->errors()),
            JSON_UNESCAPED_UNICODE,
        ));
    }

    public function test_the_report_counts_what_is_about_to_be_imported(): void
    {
        $array = $this->report()->toArray();

        $this->assertSame(3, $array['stats']['columns']);
        $this->assertSame(12, $array['stats']['fields']);
        $this->assertSame(1, $array['stats']['relations']);
        $this->assertSame(1, $array['stats']['approval_flows']);
        $this->assertSame(1, $array['stats']['print_templates']);
    }

    public function test_issues_carry_a_clickable_locator(): void
    {
        $report = $this->assertCatches('field.code_duplicate', function (array $bp): array {
            $bp['forms']['frm_customer']['fieldSchema'][2]['code'] = 'customer_name';

            return $bp;
        });

        $issue = null;

        foreach ($report->all() as $candidate) {
            if ($candidate->code === 'field.code_duplicate') {
                $issue = $candidate;
            }
        }

        $this->assertNotNull($issue);
        $this->assertSame('fields', $issue->locator['stage']);
        $this->assertSame('frm_customer', $issue->locator['column_key']);
        $this->assertSame('fld_c3', $issue->locator['field_id']);
        // error 必须给出怎么改，否则用户只知道坏了
        $this->assertNotNull($issue->suggestion);
    }

    public function test_errors_sort_before_warnings_and_outline_before_fields(): void
    {
        $array = $this->report(function (array $bp): array {
            // 一个字段错误 + 一个目录错误 + 一个字段警告
            $bp['forms']['frm_customer']['fieldSchema'][1]['code'] = '';
            $bp['columns'][1]['name'] = '';
            $bp['forms']['frm_contract']['fieldSchema'][0]['required'] = false;

            return $bp;
        })->toArray();

        $levels = array_column($array['issues'], 'level');
        $errorCount = count(array_filter($levels, static fn (string $l): bool => $l === 'error'));

        // 错误全在前面
        $this->assertSame(
            array_fill(0, $errorCount, 'error'),
            array_slice($levels, 0, $errorCount),
        );

        // 同级里目录问题排在字段问题前面：改目录常常顺带解决下游问题
        $this->assertSame('outline', $array['issues'][0]['category']);
        $this->assertFalse($array['passed']);
        $this->assertGreaterThan(0, $array['summary']['by_category']['outline']['errors']);
    }

    // ---------- 目录 ----------

    public function test_an_empty_outline_is_an_error(): void
    {
        $report = $this->report(function (array $bp): array {
            $bp['columns'] = [];

            return $bp;
        });

        $this->assertContains('outline.empty', $this->codes($report));
    }

    public function test_a_tree_of_only_groups_is_an_error(): void
    {
        $this->assertCatches('outline.no_forms', function (array $bp): array {
            $bp['columns'][1]['node_type'] = 'group';
            $bp['columns'][2]['node_type'] = 'group';

            return $bp;
        });
    }

    public function test_a_form_parent_is_an_error_because_only_groups_can_be_parents(): void
    {
        $this->assertCatches('outline.parent_not_group', function (array $bp): array {
            $bp['columns'][2]['parent_key'] = 'frm_customer';

            return $bp;
        });
    }

    public function test_a_missing_parent_is_an_error(): void
    {
        $this->assertCatches('outline.parent_missing', function (array $bp): array {
            $bp['columns'][1]['parent_key'] = 'grp_gone';

            return $bp;
        });
    }

    public function test_duplicate_column_keys_are_an_error_because_import_dedupes_on_them(): void
    {
        $this->assertCatches('outline.key_duplicate', function (array $bp): array {
            $bp['columns'][2]['key'] = 'frm_customer';

            return $bp;
        });
    }

    public function test_an_overlong_column_key_is_an_error(): void
    {
        $this->assertCatches('outline.key_too_long', function (array $bp): array {
            $bp['columns'][1]['key'] = str_repeat('a', 65);

            return $bp;
        });
    }

    public function test_an_overlong_column_name_is_an_error(): void
    {
        // 硬上限是接口的 max:100，不是 UI 的 20 —— 卡在 20 会误伤合法的长名字
        $this->assertCatches('outline.name_too_long', function (array $bp): array {
            $bp['columns'][1]['name'] = str_repeat('客', 101);

            return $bp;
        });
    }

    public function test_a_merely_long_column_name_is_only_a_warning(): void
    {
        $report = $this->assertCatches('outline.name_long', function (array $bp): array {
            $bp['columns'][1]['name'] = str_repeat('客', 30);

            return $bp;
        });

        $this->assertNotContains('outline.name_long', $this->codes($report));
    }

    public function test_an_overlong_app_name_is_an_error(): void
    {
        $this->assertCatches('outline.app_name_too_long', function (array $bp): array {
            $bp['app']['name'] = str_repeat('销', 51);

            return $bp;
        });
    }

    public function test_siblings_with_the_same_name_are_a_warning(): void
    {
        $report = $this->assertCatches('outline.name_duplicate', function (array $bp): array {
            $bp['columns'][2]['name'] = '客户档案';

            return $bp;
        });

        // 同名能导进去，只是目录里看着一样，不该阻塞
        $this->assertNotContains('outline.name_duplicate', $this->codes($report));
    }

    // ---------- 字段 ----------

    public function test_a_form_without_fields_is_an_error(): void
    {
        $this->assertCatches('field.form_empty', function (array $bp): array {
            $bp['forms']['frm_customer']['fieldSchema'] = [];

            return $bp;
        });
    }

    public function test_an_unknown_field_type_is_an_error(): void
    {
        $this->assertCatches('field.type_invalid', function (array $bp): array {
            $bp['forms']['frm_customer']['fieldSchema'][0]['type'] = 'money';

            return $bp;
        });
    }

    public function test_a_bad_field_code_is_an_error(): void
    {
        $this->assertCatches('field.code_invalid', function (array $bp): array {
            $bp['forms']['frm_customer']['fieldSchema'][0]['code'] = '_Name';

            return $bp;
        });
    }

    public function test_duplicate_order_numbers_are_an_error_because_the_designer_sorts_on_them(): void
    {
        $this->assertCatches('field.order_duplicate', function (array $bp): array {
            $bp['forms']['frm_customer']['fieldSchema'][1]['order'] = 1;

            return $bp;
        });
    }

    public function test_an_option_field_without_options_is_an_error(): void
    {
        $this->assertCatches('field.options_missing', function (array $bp): array {
            $bp['forms']['frm_customer']['fieldSchema'][3]['specialSettings']['options'] = [];

            return $bp;
        });
    }

    public function test_a_subform_inside_a_subform_is_an_error(): void
    {
        $this->assertCatches('field.subform_nested', function (array $bp): array {
            $bp['forms']['frm_contract']['fieldSchema'][6]['type'] = 'subform';

            return $bp;
        });
    }

    public function test_a_child_of_a_non_container_is_an_error(): void
    {
        $this->assertCatches('field.parent_not_container', function (array $bp): array {
            $bp['forms']['frm_contract']['fieldSchema'][6]['parentId'] = 'fld_k1';

            return $bp;
        });
    }

    public function test_a_form_with_no_required_field_is_a_warning(): void
    {
        $report = $this->assertCatches('field.no_required', function (array $bp): array {
            $bp['forms']['frm_customer']['fieldSchema'][0]['required'] = false;

            return $bp;
        });

        $this->assertNotContains('field.no_required', $this->codes($report));
    }

    // ---------- 关联 ----------

    public function test_a_relation_pointing_outside_the_import_is_an_error(): void
    {
        $this->assertCatches('relation.target_missing', function (array $bp): array {
            $bp['forms']['frm_contract']['fieldSchema'][1]['specialSettings']['__targetFormKey'] = 'frm_gone';

            return $bp;
        });
    }

    public function test_an_unresolved_relation_is_only_a_warning(): void
    {
        $report = $this->assertCatches('relation.no_target', function (array $bp): array {
            unset($bp['forms']['frm_contract']['fieldSchema'][1]['specialSettings']['__targetFormKey']);

            return $bp;
        });

        // 导入后人工选数据源即可，不该卡住整次导入
        $this->assertNotContains('relation.no_target', $this->codes($report));
    }

    public function test_a_mapping_rule_whose_source_field_vanished_is_an_error(): void
    {
        $this->assertCatches('relation.mapping_source_missing', function (array $bp): array {
            $bp['forms']['frm_contract']['fieldSchema'][1]['specialSettings']['mappingRules'][0]['sourceFieldId'] = 'fld_gone';

            return $bp;
        });
    }

    public function test_a_mapping_rule_writing_into_a_missing_field_is_an_error(): void
    {
        $this->assertCatches('relation.mapping_target_missing', function (array $bp): array {
            $bp['forms']['frm_contract']['fieldSchema'][1]['specialSettings']['mappingRules'][0]['targetFieldId'] = 'fld_gone';

            return $bp;
        });
    }

    public function test_a_display_field_that_does_not_exist_on_the_target_is_a_warning(): void
    {
        $report = $this->assertCatches('relation.display_field_missing', function (array $bp): array {
            $bp['forms']['frm_contract']['fieldSchema'][1]['specialSettings']['selectedDisplayFields'] = ['不存在的列'];

            return $bp;
        });

        $this->assertNotContains('relation.display_field_missing', $this->codes($report));
    }

    // ---------- 审批 ----------

    public function test_an_approval_condition_on_a_missing_field_is_an_error(): void
    {
        $this->assertCatches('approval.condition_field_missing', function (array $bp): array {
            $bp['approval_flows'][0]['flow']['nodes'][1]['branches'][0]['condition']['rules'][0]['fieldId'] = 'fld_gone';

            return $bp;
        });
    }

    public function test_an_approver_field_from_another_form_is_an_error(): void
    {
        $this->assertCatches('approval.member_field_missing', function (array $bp): array {
            $bp['approval_flows'][0]['flow']['nodes'][1]['branches'][0]['children'][0]['approver']['memberFieldId'] = 'fld_c1';

            return $bp;
        });
    }

    public function test_an_approver_field_of_the_wrong_type_is_an_error(): void
    {
        $this->assertCatches('approval.member_field_wrong_type', function (array $bp): array {
            $bp['approval_flows'][0]['flow']['nodes'][1]['branches'][0]['children'][0]['approver']['memberFieldId'] = 'fld_k1';

            return $bp;
        });
    }

    public function test_the_unsupported_role_mode_is_an_error(): void
    {
        $this->assertCatches('approval.mode_unsupported', function (array $bp): array {
            $bp['approval_flows'][0]['flow']['nodes'][0]['approver']['mode'] = 'role';

            return $bp;
        });
    }

    public function test_a_condition_without_a_default_branch_is_an_error(): void
    {
        $this->assertCatches('approval.default_branch', function (array $bp): array {
            array_pop($bp['approval_flows'][0]['flow']['nodes'][1]['branches']);

            return $bp;
        });
    }

    public function test_an_approval_flow_on_a_plain_form_is_an_error(): void
    {
        $this->assertCatches('approval.not_flow_form', function (array $bp): array {
            $bp['approval_flows'][0]['__columnKey'] = 'frm_customer';

            return $bp;
        });
    }

    public function test_an_uncovered_flow_form_is_a_warning(): void
    {
        $report = $this->assertCatches('approval.flow_form_uncovered', function (array $bp): array {
            $bp['approval_flows'] = [];

            return $bp;
        });

        $this->assertNotContains('approval.flow_form_uncovered', $this->codes($report));
    }

    // ---------- 打印 ----------

    public function test_a_binding_to_a_missing_field_is_an_error(): void
    {
        $this->assertCatches('print.binding_missing', function (array $bp): array {
            $bp['print_templates'][0]['data']['cells'][0][1]['binding']['fieldCode'] = 'gone';

            return $bp;
        });
    }

    public function test_a_subform_column_bound_in_the_main_grid_is_an_error(): void
    {
        $this->assertCatches('print.binding_missing', function (array $bp): array {
            // 子表列放主网格，打印出来永远是空的
            $bp['print_templates'][0]['data']['cells'][0][1]['binding']['fieldCode'] = 'product';

            return $bp;
        });
    }

    public function test_a_detail_column_missing_its_subform_scope_is_an_error(): void
    {
        $this->assertCatches('print.subform_binding_unscoped', function (array $bp): array {
            unset($bp['print_templates'][0]['data']['subformRegions'][0]['cells'][1][0]['binding']['subformFieldId']);

            return $bp;
        });
    }

    public function test_a_detail_table_pointing_at_a_deleted_subform_is_an_error(): void
    {
        $this->assertCatches('print.subform_missing', function (array $bp): array {
            $bp['print_templates'][0]['data']['subformRegions'][0]['tables'][0]['subformFieldId'] = 'fld_gone';

            return $bp;
        });
    }

    public function test_a_merge_running_off_the_grid_is_an_error(): void
    {
        $this->assertCatches('print.merge_out_of_range', function (array $bp): array {
            $bp['print_templates'][0]['data']['merges'] = [['r1' => 0, 'c1' => 0, 'r2' => 0, 'c2' => 9]];

            return $bp;
        });
    }

    public function test_two_default_templates_on_one_form_is_an_error(): void
    {
        $this->assertCatches('print.multiple_defaults', function (array $bp): array {
            $second = $bp['print_templates'][0];
            $second['name'] = '副本';
            $bp['print_templates'][] = $second;

            return $bp;
        });
    }

    public function test_two_templates_with_the_same_name_is_an_error(): void
    {
        $this->assertCatches('print.name_duplicate', function (array $bp): array {
            $second = $bp['print_templates'][0];
            $second['is_default'] = false;
            $bp['print_templates'][] = $second;

            return $bp;
        });
    }

    public function test_a_template_on_a_deleted_column_is_an_error(): void
    {
        $this->assertCatches('print.column_missing', function (array $bp): array {
            $bp['print_templates'][0]['__columnKey'] = 'frm_gone';

            return $bp;
        });
    }
}
