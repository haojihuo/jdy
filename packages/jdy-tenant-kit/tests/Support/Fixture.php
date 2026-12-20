<?php

namespace Jdy2\TenantKit\Tests\Support;

use Jdy2\TenantKit\Store\Db;

/**
 * 造一个「小企业」：一个系统，分组 / 流程表单（两版定义、审批 active+history、打印模板）/ 普通表单（关联数据指向流程表单）/ 看板。
 * 全部经 EmulatedWriter 写入，SQLite 与 MySQL 都能用；字段、审批、打印的结构照线上真实数据的形状（2026-12-07 只读核对）。
 *
 * @return array{app: int, group: int, hazard: int, area: int, board: int, flow_history: int, print: int}
 */
final class Fixture
{
    public static function field(string $id, string $code, string $type, string $label, array $settings = [], array $extra = []): array
    {
        return $extra + ['id' => $id, 'code' => $code, 'type' => $type, 'label' => $label, 'order' => (int) substr($id, 4), 'tabId' => null, 'visible' => true, 'parentId' => null, 'readonly' => false, 'required' => false, 'layoutSpan' => '1/2', 'specialSettings' => $settings];
    }

    public static function seed(EmulatedWriter $w, Db $db): array
    {
        $app = $w->createApp('安全管理');
        $group = $w->createColumn($app, 'group', '台账', null, 'seed:g');
        $hazard = $w->createColumn($app, 'flow_form', '隐患登记', $group, 'seed:h');
        $area = $w->createColumn($app, 'form', '区域档案', null, 'seed:a');
        $board = $w->createColumn($app, 'dashboard', '安全看板', null, 'seed:b');

        $areaSchema = ['formSchema' => ['title' => '区域档案', 'fieldCodeSeq' => 3, 'layoutMode' => 'triple'], 'fieldSchema' => [
            self::field('fld_1', 'area_code', 'serial_number', '区域编号'),
            self::field('fld_2', 'area_name', 'input_text', '区域名称', ['maxLength' => 50]),
            self::field('fld_3', 'area_manager', 'member_picker', '区域负责人', ['scope' => 'all_members', 'customScopeMembers' => []]),
        ]];
        $w->createDefinition($app, $area, $areaSchema);
        $areaDef = (int) $w->latestDefinitionId($app, $area);

        $v1 = ['formSchema' => ['title' => '隐患登记', 'fieldCodeSeq' => 3], 'fieldSchema' => [self::field('fld_1', 'title', 'input_text', '隐患描述')]];
        $w->createDefinition($app, $hazard, $v1);
        $hazardSchema = ['formSchema' => ['title' => '隐患登记', 'fieldCodeSeq' => 6, 'buttonConfig' => ['draft' => true, 'submit' => true]], 'fieldSchema' => [
            self::field('fld_1', 'title', 'input_text', '隐患描述', ['maxLength' => 200]),
            self::field('fld_2', 'level', 'select', '隐患等级', ['options' => [['label' => '一般'], ['label' => '重大']]]),
            self::field('fld_3', 'area', 'select_data', '所在区域', [
                'sourceSystemId' => $app, 'sourceColumnId' => $area, 'sourceDefinitionId' => $areaDef, 'sourceFormName' => '区域档案',
                'mappingRules' => [['id' => 'map_1', 'sourceFieldId' => 'fld_2', 'targetFieldId' => 'fld_4']],
            ]),
            self::field('fld_4', 'area_name', 'input_text', '区域名称'),
            self::field('fld_5', 'cost', 'number', '整改费用'),
            self::field('fld_6', 'cost_total', 'number', '费用合计', ['formulaText' => '{整改费用}*1.1']),
        ]];
        $w->createDefinition($app, $hazard, $hazardSchema);

        $flowOld = $w->createApprovalFlow($app, $hazard, ['nodes' => [['id' => 'appr_1', 'name' => '旧版审批', 'type' => 'approval', 'approver' => ['mode' => 'deptLeader']]], 'settings' => []]);
        $w->enableApprovalFlow($app, $flowOld);
        $flow = $w->createApprovalFlowVersion($app, $hazard);
        $w->saveApprovalFlow($app, $hazard, $flow, ['nodes' => [
            ['id' => 'appr_1', 'name' => '部门负责人审批', 'type' => 'approval', 'approver' => ['mode' => 'deptLeader', 'members' => [], 'deptLeaderLevel' => 1], 'fields' => [['fieldId' => 'fld_2', 'perm' => 'edit']]],
            ['id' => 'cond_1', 'name' => '重大隐患', 'type' => 'condition', 'rules' => [['fieldId' => 'fld_2', 'op' => 'eq', 'value' => '重大']]],
            ['id' => 'appr_2', 'name' => '安全总监审批', 'type' => 'approval', 'approver' => ['mode' => 'member', 'members' => [['id' => '2', 'name' => '张三']]]],
        ], 'settings' => ['revokeRule' => 'before_approve']]);
        $w->enableApprovalFlow($app, $flow);

        $print = $w->createPrintTemplate($app, $hazard, '隐患整改通知书', [
            'cells' => [[['value' => '隐患描述', 'binding' => null], ['value' => '{{隐患描述}}', 'binding' => ['type' => 'field', 'fieldCode' => 'title', 'fieldLabel' => '隐患描述']]], [['value' => '费用', 'binding' => ['type' => 'field', 'fieldCode' => 'cost']]]],
            'paper' => ['size' => 'A4', 'orientation' => 'portrait'], 'merges' => [], 'colWidths' => [120, 300], 'rowHeights' => [32, 32], 'printOptions' => ['watermark' => false], 'subformRegions' => [],
        ]);

        $w->publishForm($app, $hazard, [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => [2, 3]], ['data_scope' => 'manage_own', 'member_scope' => 'all', 'sort_order' => 1]]);
        $w->publishForm($app, $area, null);
        $dash = $w->createPageDefinition($app, $board, 'dashboard', ['pageId' => 'dashboard_'.$board, 'widgets' => [['id' => 'w1', 'type' => 'stat', 'dataSource' => ['sourceType' => 'form', 'sourceId' => $hazard, 'systemId' => $app, 'columnId' => $hazard], 'dataBinding' => ['value' => ['fieldId' => 'fld_5']]]]]);
        $w->publishPage($app, $board, $dash, null);

        // 两条业务数据：流程表单「有数据」，删字段时审核页要显示条数
        foreach ([1, 2] as $i) {
            $db->insert('form_instances_index', ['definition_id' => (int) $w->latestDefinitionId($app, $hazard), 'mongo_instance_id' => sprintf('%024d', $i), 'system_id' => $app, 'column_id' => $hazard, 'status' => 'submitted', 'created_by' => 2, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
        }

        return ['app' => $app, 'group' => $group, 'hazard' => $hazard, 'area' => $area, 'board' => $board, 'flow_history' => $flowOld, 'print' => $print];
    }

    /** 模拟伙伴在沙箱里的一轮修改（经同一套「服务写口」语义） @return array<string, int> */
    public static function partnerEdits(EmulatedWriter $w, array $ids): array
    {
        $app = $ids['app'];
        // 1 系统改名、栏目改名、把区域档案移进「台账」分组
        $w->renameApp($app, '安全生产管理');
        $w->renameColumn($app, $ids['hazard'], '隐患排查登记');
        $w->moveColumn($app, $ids['area'], $ids['group']);
        // 2 表单：删掉「区域名称」(fld_4，无引用)、加「整改期限」、等级加一个选项；同时把映射规则里对 fld_4 的引用改掉
        $schema = self::hazardAfterEdit($ids);
        $w->createDefinition($app, $ids['hazard'], $schema);
        // 3 审批：加一个抄送节点
        $flow = $w->createApprovalFlowVersion($app, $ids['hazard']);
        $w->saveApprovalFlow($app, $ids['hazard'], $flow, ['nodes' => [
            ['id' => 'appr_1', 'name' => '部门负责人审批', 'type' => 'approval', 'approver' => ['mode' => 'deptLeader', 'members' => [], 'deptLeaderLevel' => 1], 'fields' => [['fieldId' => 'fld_2', 'perm' => 'edit']]],
            ['id' => 'cond_1', 'name' => '重大隐患', 'type' => 'condition', 'rules' => [['fieldId' => 'fld_2', 'op' => 'eq', 'value' => '重大']]],
            ['id' => 'appr_2', 'name' => '安全总监审批', 'type' => 'approval', 'approver' => ['mode' => 'member', 'members' => [['id' => '2', 'name' => '张三']]]],
            ['id' => 'cc_1', 'name' => '抄送安全员', 'type' => 'cc', 'cc' => ['mode' => 'member', 'members' => [['id' => '3', 'name' => '李四']]]],
        ], 'settings' => ['revokeRule' => 'before_approve']]);
        $w->enableApprovalFlow($app, $flow);
        // 4 打印：改纸张方向
        $w->updatePrintTemplate($app, $ids['print'], '隐患整改通知书', [
            'cells' => [[['value' => '隐患描述', 'binding' => null], ['value' => '{{隐患描述}}', 'binding' => ['type' => 'field', 'fieldCode' => 'title', 'fieldLabel' => '隐患描述']]], [['value' => '费用', 'binding' => ['type' => 'field', 'fieldCode' => 'cost']]]],
            'paper' => ['size' => 'A4', 'orientation' => 'landscape'], 'merges' => [], 'colWidths' => [120, 300], 'rowHeights' => [32, 32], 'printOptions' => ['watermark' => false], 'subformRegions' => [],
        ]);
        // 5 新建栏目 + 新表单（关联数据指向已有的区域档案）+ 新打印模板
        $newCol = $w->createColumn($app, 'form', '整改验收', $ids['group'], 'sbx:new1');
        $w->createDefinition($app, $newCol, ['formSchema' => ['title' => '整改验收', 'fieldCodeSeq' => 2], 'fieldSchema' => [
            self::field('fld_1', 'result', 'radio', '验收结论', ['options' => [['label' => '通过'], ['label' => '不通过']]]),
            self::field('fld_2', 'area', 'select_data', '区域', ['sourceSystemId' => $app, 'sourceColumnId' => $ids['area']]),
        ]]);
        $newPrint = $w->createPrintTemplate($app, $newCol, '验收单', ['cells' => [[['value' => '结论', 'binding' => ['type' => 'field', 'fieldCode' => 'result']]]], 'paper' => ['size' => 'A5']]);

        return ['new_col' => $newCol, 'new_print' => $newPrint];
    }

    public static function hazardAfterEdit(array $ids): array
    {
        return ['formSchema' => ['title' => '隐患登记', 'fieldCodeSeq' => 7, 'buttonConfig' => ['draft' => true, 'submit' => true]], 'fieldSchema' => [
            self::field('fld_1', 'title', 'input_text', '隐患描述', ['maxLength' => 200]),
            self::field('fld_2', 'level', 'select', '隐患等级', ['options' => [['label' => '一般'], ['label' => '较大'], ['label' => '重大']]]),
            self::field('fld_3', 'area', 'select_data', '所在区域', [
                'sourceSystemId' => $ids['app'], 'sourceColumnId' => $ids['area'], 'sourceFormName' => '区域档案',
                'mappingRules' => [],
            ]),
            self::field('fld_5', 'cost', 'number', '整改费用'),
            self::field('fld_6', 'cost_total', 'number', '费用合计', ['formulaText' => '{整改费用}*1.1']),
            self::field('fld_7', 'deadline', 'date', '整改期限'),
        ]];
    }
}
