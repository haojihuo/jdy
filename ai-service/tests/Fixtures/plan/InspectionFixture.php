<?php

namespace Tests\Fixtures\plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FormDocumentFactory;

/**
 * 原型里的「巡检单」例子（契约 43 · 4.2）：门店档案 / 巡检单 / 整改单 / 巡检统计（+ 新建的复查单）。
 *
 * base()       改前的蓝图（覆盖 ReferenceIndex 的每一种 kind）
 * candidate()  手工做的「改后」：店名改成从门店档案选、整改期限挪到整改单、删备注、新建复查单
 */
final class InspectionFixture
{
    public static function f(string $id, string $code, string $label, string $type, array $extra = []): array
    {
        return array_replace_recursive([
            'id' => $id, 'parentId' => null, 'order' => 0, 'code' => $code, 'label' => $label, 'type' => $type,
            'layoutSpan' => in_array($type, ['textarea', 'subform'], true) ? 'full' : '1/3',
            'required' => false, 'readonly' => false, 'visible' => true, 'description' => '', 'specialSettings' => [],
        ], $extra);
    }

    public static function columns(): array
    {
        return [
            ['key' => 'grp_insp', 'name' => '巡检管理', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'grp_store', 'name' => '门店管理', 'node_type' => 'group', 'parent_key' => null],
            ['key' => 'col_store', 'name' => '门店档案', 'node_type' => 'form', 'parent_key' => 'grp_store'],
            ['key' => 'col_inspect', 'name' => '巡检单', 'node_type' => 'flow_form', 'parent_key' => 'grp_insp'],
            ['key' => 'col_fix', 'name' => '整改单', 'node_type' => 'flow_form', 'parent_key' => 'grp_insp'],
            ['key' => 'dash_home', 'name' => '巡检看板', 'node_type' => 'dashboard', 'parent_key' => 'grp_insp'],
        ];
    }

    public static function storeFields(): array
    {
        return [self::f('fld_st_name', 'store_name', '门店名称', 'input_text', ['required' => true])];
    }

    public static function inspectFields(): array
    {
        return [
            self::f('fld_ins_no', 'no', '巡检单号', 'serial_number'),
            self::f('fld_ins_store', 'store', '店名', 'input_text', ['required' => true]),
            self::f('fld_ins_due', 'due', '整改期限', 'date_time'),
            self::f('fld_ins_remark', 'remark', '备注', 'textarea'),
            self::f('fld_ins_items', 'items', '巡检项目', 'subform'),
            self::f('fld_ins_item_name', 'item_name', '检查项', 'input_text', ['parentId' => 'fld_ins_items']),
        ];
    }

    public static function fixFields(bool $remarkMapping = true): array
    {
        $rules = [['id' => 'map_1', 'sourceFieldId' => 'fld_ins_store', 'sourceDisplayPath' => '店名', 'sourceType' => 'input_text', 'targetFieldId' => 'fld_fix_store', 'targetFieldLabel' => '店名']];
        if ($remarkMapping) {
            $rules[] = ['id' => 'map_2', 'sourceFieldId' => 'fld_ins_remark', 'sourceDisplayPath' => '备注', 'sourceType' => 'textarea', 'targetFieldId' => 'fld_fix_remark', 'targetFieldLabel' => '巡检备注'];
        }

        return [
            self::f('fld_fix_inspect', 'inspect', '对应巡检单', 'select_data', ['specialSettings' => [
                '__targetFormKey' => 'col_inspect', 'mappingRules' => $rules, 'selectedDisplayFields' => ['巡检单号', '不存在的项'],
            ]]),
            self::f('fld_fix_store', 'store', '店名', 'input_text'),
            self::f('fld_fix_remark', 'remark', '巡检备注', 'textarea'),
            self::f('fld_fix_owner', 'owner', '整改负责人', 'member_picker'),
            self::f('fld_fix_cost', 'cost', '整改费用', 'number'),
            self::f('fld_fix_total', 'total', '费用合计', 'number', ['specialSettings' => ['defaultMode' => 'formula', 'defaultFormulaText' => '[整改费用] * 2']]),
        ];
    }

    public static function fixFlow(): array
    {
        $approver = static fn (string $mode, string $fid = '', string $label = ''): array => ['mode' => $mode, 'members' => [], 'roles' => [], 'memberFieldId' => $fid, 'memberFieldLabel' => $label, 'memberFieldMulti' => false, 'deptLeaderLevel' => 1, 'strategy' => 'all'];

        return ['__columnKey' => 'col_fix', 'form_name' => '整改单', 'pattern_code' => 'custom', 'params' => [], 'flow' => ['nodes' => [
            ['id' => 'node_a', 'type' => 'approval', 'name' => '店长整改', 'approver' => $approver('memberField', 'fld_fix_owner', '整改负责人'), 'fields' => [['fieldId' => 'fld_fix_store', 'visibility' => 'readonly']]],
            ['id' => 'cond_1', 'type' => 'condition', 'name' => '按费用分支', 'branches' => [
                ['id' => 'br_1', 'name' => '费用大', 'isDefault' => false, 'condition' => ['logic' => 'all', 'rules' => [['id' => 'rule_1', 'fieldId' => 'fld_fix_cost', 'operator' => 'gte', 'value' => '1000']]],
                    'children' => [['id' => 'node_b', 'type' => 'approval', 'name' => '区域经理复核', 'approver' => $approver('deptLeader'), 'fields' => []]]],
                ['id' => 'br_2', 'name' => '其它', 'isDefault' => true, 'condition' => ['logic' => 'all', 'rules' => []], 'children' => []],
            ]],
        ], 'settings' => ['revokeRule' => 'before_approve']]];
    }

    public static function stats(array $codes = ['store', 'no', 'ghost']): array
    {
        return ['__columnKey' => 'col_inspect', 'form_name' => '巡检单', 'pattern_code' => 'inspect_stats', 'name' => '巡检统计', 'kind' => 'report',
            'data' => ['nodes' => [
                ['client_id' => 'n1', 'type' => 'input', 'name' => '输入', 'config' => ['dataset_code' => '{{cube:col_inspect}}', 'select_field_codes' => $codes]],
                ['client_id' => 'n2', 'type' => 'aggregate', 'name' => '分组', 'config' => ['groupFields' => [['field_code' => 'store']], 'metrics' => [['field_code' => 'no', 'agg' => 'count', 'alias_name' => 'cnt']]]],
            ], 'edges' => [['from_client_id' => 'n1', 'to_client_id' => 'n2']]]];
    }

    public static function print(): array
    {
        return ['__columnKey' => 'col_inspect', 'form_name' => '巡检单', 'pattern_code' => 'standard_document', 'name' => '巡检单打印', 'is_default' => true,
            'data' => ['cells' => [[
                ['value' => '{{店名}}', 'binding' => ['type' => 'field', 'fieldCode' => 'store', 'fieldLabel' => '店名']],
                ['value' => '{{备注}}', 'binding' => ['type' => 'field', 'fieldCode' => 'remark', 'fieldLabel' => '备注']],
            ]]]];
    }

    public static function base(bool $remarkMapping = true): Blueprint
    {
        return Blueprint::fromArray([
            'app' => ['name' => '门店巡检'],
            'columns' => self::columns(),
            'forms' => [
                'col_store' => FormDocumentFactory::make('门店档案', self::storeFields()),
                'col_inspect' => FormDocumentFactory::make('巡检单', self::inspectFields()),
                'col_fix' => FormDocumentFactory::make('整改单', self::fixFields($remarkMapping)),
            ],
            'approval_flows' => [self::fixFlow()],
            'data_flows' => [self::stats()],
            'print_templates' => [self::print()],
            'dashboards' => [['__columnKey' => 'dash_home', 'name' => '巡检看板', 'widgets' => [['kind' => 'metric', 'title' => '巡检数', 'column_key' => 'col_inspect', 'metric' => ['code' => 'no', 'aggregation' => 'count']]]]],
        ]);
    }

    /**
     * 原型例子的「改后」。
     *
     * @param  bool  $cleanMapping  补丁器顺手清掉了整改单里指向「备注」的带入规则
     */
    public static function candidate(bool $cleanMapping = false): Blueprint
    {
        $inspect = array_values(array_filter(self::inspectFields(), static fn (array $f): bool => ! in_array($f['id'], ['fld_ins_due', 'fld_ins_remark'], true)));
        foreach ($inspect as &$f) {
            if ($f['id'] === 'fld_ins_store') {
                $f['type'] = 'select_data';
                $f['specialSettings'] = ['__targetFormKey' => 'col_store', 'mappingRules' => [], 'selectedDisplayFields' => ['门店名称']];
            }
        }
        unset($f);
        $fix = self::fixFields(! $cleanMapping);
        $fix[] = self::f('fld_fix_due', 'due', '整改期限', 'date_time', ['required' => true]);
        $columns = self::columns();
        $columns[] = ['key' => 'col_recheck', 'name' => '复查单', 'node_type' => 'form', 'parent_key' => 'grp_insp'];

        return Blueprint::fromArray([
            'app' => ['name' => '门店巡检'],
            'columns' => $columns,
            'forms' => [
                'col_store' => FormDocumentFactory::make('门店档案', self::storeFields()),
                'col_inspect' => FormDocumentFactory::make('巡检单', $inspect),
                'col_fix' => FormDocumentFactory::make('整改单', $fix),
                'col_recheck' => FormDocumentFactory::make('复查单', [
                    self::f('fld_rc_fix', 'fix', '对应整改单', 'select_data', ['required' => true, 'specialSettings' => ['__targetFormKey' => 'col_fix', 'mappingRules' => [], 'selectedDisplayFields' => []]]),
                ]),
            ],
            'approval_flows' => [self::fixFlow()],
            'data_flows' => [self::stats()],
            'print_templates' => [self::print()],
            'dashboards' => [['__columnKey' => 'dash_home', 'name' => '巡检看板', 'widgets' => [['kind' => 'metric', 'title' => '巡检数', 'column_key' => 'col_inspect', 'metric' => ['code' => 'no', 'aggregation' => 'count']]]]],
        ]);
    }
}
