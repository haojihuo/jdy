<?php

namespace Tests\Support;

/**
 * AI 鼠标搭建用的固定蓝图样本：3 张、10 张、40 张。只有数据，同一个参数永远得到同一份。
 */
final class CubeBlueprints
{
    private static int $n = 0;

    /** @return array<string, mixed> */
    public static function field(string $id, string $code, string $label, string $type, array $extra = []): array
    {
        return array_replace(['id' => $id, 'code' => $code, 'label' => $label, 'type' => $type, 'order' => ++self::$n, 'required' => false, 'visible' => true, 'readonly' => false, 'specialSettings' => []], $extra);
    }

    /** @param list<string> $labels */
    public static function options(array $labels, array $more = []): array
    {
        return ['specialSettings' => ['options' => array_map(static fn (string $l): array => ['label' => $l, 'color' => '#2080f0'], $labels)] + $more];
    }

    public static function link(string $target, array $display = [], array $rules = []): array
    {
        return ['specialSettings' => ['__targetFormKey' => $target, 'selectedDisplayFields' => $display, '__mappingRules' => $rules]];
    }

    public static function group(string $key, string $name, string $parent = ''): array
    {
        return ['key' => $key, 'name' => $name, 'node_type' => 'group', 'parent_key' => $parent];
    }

    public static function form(string $key, string $name, string $parent = '', bool $flow = false): array
    {
        return ['key' => $key, 'name' => $name, 'node_type' => $flow ? 'flow_form' : 'form', 'parent_key' => $parent];
    }

    public static function approve(string $name, array $approver = ['mode' => 'deptLeader', 'deptLeaderLevel' => 1, 'strategy' => 'any']): array
    {
        return ['id' => 'a_'.$name, 'type' => 'approval', 'name' => $name, 'approver' => $approver];
    }

    /** @param list<array<string, mixed>>|null $rules null = 兜底分支 */
    public static function branch(string $name, ?array $rules, array $children, int $priority = 1): array
    {
        return ['id' => 'b_'.$name, 'name' => $name, 'priority' => $priority, 'isDefault' => $rules === null, 'condition' => ['logic' => 'all', 'rules' => $rules ?? []], 'children' => $children];
    }

    public static function rule(string $fieldId, string $op, mixed $value = '', mixed $value2 = ''): array
    {
        return ['fieldId' => $fieldId, 'operator' => $op, 'value' => $value, 'value2' => $value2];
    }

    public static function flow(string $form, array $nodes): array
    {
        return ['__columnKey' => $form, 'flow' => ['nodes' => $nodes]];
    }

    /** 设备维修：目录里故意把业务表单排在基础资料前面 */
    public static function three(): array
    {
        return [
            'app' => ['name' => '设备管理'],
            'columns' => [
                self::group('grp_dev', '设备管理'),
                self::form('frm_repair', '维修申请', 'grp_dev', true),
                self::form('frm_device', '设备档案', 'grp_dev'),
                self::form('frm_check', '巡检记录', 'grp_dev'),
            ],
            'forms' => [
                'frm_repair' => ['fieldSchema' => [
                    self::field('r1', 'repair_no', '维修单号', 'serial_number'),
                    self::field('r2', 'device', '维修设备', 'select_data', ['required' => true] + self::link('frm_device', ['设备名称', '设备编号'], [['from' => 'place', 'to' => 'place']])),
                    self::field('r3', 'place', '存放位置', 'input_text'),
                    self::field('r4', 'level', '紧急程度', 'radio', ['required' => true] + self::options(['一般', '紧急'], ['defaultValue' => '一般'])),
                    self::field('r5', 'fee', '预计费用', 'number', ['required' => true, 'specialSettings' => ['precision' => 2]]),
                    self::field('r6', 'detail', '故障描述', 'textarea', ['description' => '写清什么时候坏的']),
                    self::field('r7', 'parts', '更换配件', 'subform'),
                    self::field('r8', 'part_name', '配件名称', 'input_text', ['parentId' => 'r7', 'required' => true]),
                    self::field('r9', 'part_qty', '数量', 'number', ['parentId' => 'r7']),
                    self::field('r10', 'part_price', '单价', 'number', ['parentId' => 'r7']),
                    self::field('r11', 'part_sum', '小计', 'number', ['parentId' => 'r7', 'readonly' => true, 'specialSettings' => ['defaultMode' => 'formula', 'defaultFormulaText' => '[更换配件-数量]*[更换配件-单价]']]),
                ]],
                'frm_device' => ['fieldSchema' => [
                    self::field('d1', 'device_name', '设备名称', 'input_text', ['required' => true]),
                    self::field('d2', 'device_no', '设备编号', 'serial_number'),
                    self::field('d3', 'place', '存放位置', 'input_text', ['layoutSpan' => '1/2']),
                    self::field('d4', 'kind', '设备类型', 'select', self::options(['生产', '办公', '运输'])),
                ]],
                'frm_check' => ['fieldSchema' => [
                    self::field('c1', 'device', '巡检设备', 'select_data', self::link('frm_device')),
                    self::field('c2', 'result', '巡检结果', 'radio', self::options(['正常', '异常'])),
                    self::field('c3', 'photo', '现场照片', 'image_upload'),
                ]],
            ],
            'approval_flows' => [self::flow('frm_repair', [
                self::approve('主管审批'),
                ['id' => 'c', 'type' => 'condition', 'name' => '按费用', 'branches' => [
                    self::branch('费用较高', [self::rule('r5', 'gte', '5000')], [self::approve('上级审批', ['mode' => 'deptLeader', 'deptLeaderLevel' => 2, 'strategy' => 'any'])]),
                    self::branch('其他情况', null, [], 2),
                ]],
            ])],
        ];
    }

    /**
     * $count 张：前四分之一是基础资料，后面每张引用一到两张基础资料和前一张业务表单，每三张一张要审批。
     */
    public static function many(int $count): array
    {
        $bases = max(2, intdiv($count, 4));
        $groups = max(2, intdiv($count, 8));
        $columns = [];
        for ($g = 1; $g <= $groups; $g++) {
            $columns[] = self::group('grp_'.$g, '业务板块'.$g);
        }
        $forms = $flows = $business = [];

        for ($i = 1; $i <= $count; $i++) {
            $key = 'frm_'.$i;
            $isBase = $i > $count - $bases; // 基础资料排在目录最后，逼着重新排序
            $flow = ! $isBase && $i % 3 === 0;
            $name = $isBase ? '基础资料'.$i : '业务单据'.$i;
            $columns[] = self::form($key, $name, 'grp_'.(($i - 1) % $groups + 1), $flow);
            $f = [
                self::field("f{$i}_1", 'name', $isBase ? '名称' : '事项', 'input_text', ['required' => true]),
                self::field("f{$i}_2", 'no', '编号', 'serial_number'),
                self::field("f{$i}_3", 'kind', '分类', 'select', self::options(['甲类', '乙类', '丙类'])),
                self::field("f{$i}_4", 'day', '日期', 'date_time'),
                self::field("f{$i}_5", 'owner', '负责人', 'member_picker'),
                self::field("f{$i}_6", 'dept', '部门', 'department_picker'),
                self::field("f{$i}_7", 'phone', '联系电话', 'input_text'),
                self::field("f{$i}_8", 'note', '备注', 'textarea'),
            ];
            if (! $isBase) {
                $a = 'frm_'.($count - $bases + 1 + $i % $bases);
                array_push($f,
                    self::field("f{$i}_9", 'base', '关联资料', 'select_data', ['required' => true] + self::link($a, ['名称', '编号'], [['from' => 'phone', 'to' => 'phone']])),
                    self::field("f{$i}_10", 'amount', '金额', 'number', ['required' => true]),
                    self::field("f{$i}_11", 'qty', '数量', 'number'),
                    self::field("f{$i}_12", 'total', '合计', 'number', ['readonly' => true, 'specialSettings' => ['defaultMode' => 'formula', 'defaultFormulaText' => '[金额]*[数量]']]),
                    self::field("f{$i}_13", 'lines', '明细', 'subform'),
                    self::field("f{$i}_14", 'item', '品名', 'input_text', ['parentId' => "f{$i}_13", 'required' => true]),
                    self::field("f{$i}_15", 'item_qty', '数量', 'number', ['parentId' => "f{$i}_13"]),
                    self::field("f{$i}_16", 'files', '附件', 'attachment'),
                );
                if ($business !== []) {
                    $f[] = self::field("f{$i}_17", 'prev', '上游单据', 'select_data', self::link(end($business)));
                }
                $business[] = $key;
            }
            if ($flow) {
                $flows[] = self::flow($key, [self::approve('主管审批'), ['id' => 'c', 'type' => 'condition', 'branches' => [
                    self::branch('大额', [self::rule("f{$i}_10", 'gte', '10000')], [self::approve('负责人审批', ['mode' => 'memberField', 'memberFieldId' => "f{$i}_5", 'strategy' => 'all'])]),
                    self::branch('其他情况', null, [], 2),
                ]]]);
            }
            $forms[$key] = ['fieldSchema' => $f];
        }

        return ['app' => ['name' => '综合管理'], 'columns' => $columns, 'forms' => $forms, 'approval_flows' => $flows];
    }
}
