<?php

namespace Tests\Unit;

use App\Domain\Generation\Contract\ColumnTreeNormalizer;
use PHPUnit\Framework\TestCase;

class ColumnTreeNormalizerTest extends TestCase
{
    /** @return array{columns: array<int, array>, notes: array<int, array>} */
    private function normalize(array $raw, array $selected = []): array
    {
        return (new ColumnTreeNormalizer)->normalize($raw, $selected);
    }

    private function codes(array $result): array
    {
        return array_column($result['notes'], 'code');
    }

    private function keyed(array $result): array
    {
        return array_column($result['columns'], null, 'key');
    }

    public function test_a_well_formed_tree_survives_untouched(): void
    {
        $result = $this->normalize([
            ['key' => 'grp_customer', 'name' => '客户管理', 'node_type' => 'group'],
            ['key' => 'frm_customer', 'name' => '客户档案', 'node_type' => 'form', 'parent_key' => 'grp_customer', 'module' => 'customer'],
            ['key' => 'frm_contract', 'name' => '合同', 'node_type' => 'flow_form', 'parent_key' => 'grp_customer', 'module' => 'contract'],
        ], ['customer', 'contract']);

        $this->assertSame([], $this->codes($result));
        $this->assertCount(3, $result['columns']);
        $this->assertSame(['grp_customer', 'frm_customer', 'frm_contract'], array_column($result['columns'], 'key'));
    }

    public function test_parents_always_precede_their_children(): void
    {
        // 模型经常先列表单再列分组；导入按数组顺序建节点，顺序错了就拿不到 parent_id
        $result = $this->normalize([
            ['key' => 'frm_deep', 'name' => '深层表单', 'node_type' => 'form', 'parent_key' => 'grp_inner', 'module' => 'm'],
            ['key' => 'grp_inner', 'name' => '内层分组', 'node_type' => 'group', 'parent_key' => 'grp_outer'],
            ['key' => 'grp_outer', 'name' => '外层分组', 'node_type' => 'group'],
        ], ['m']);

        $keys = array_column($result['columns'], 'key');
        $positions = array_flip($keys);

        $this->assertLessThan($positions['grp_inner'], $positions['grp_outer']);
        $this->assertLessThan($positions['frm_deep'], $positions['grp_inner']);
        $this->assertSame([0, 1, 2], array_column($result['columns'], 'depth'));
    }

    public function test_a_form_used_as_a_parent_becomes_a_group(): void
    {
        // 平台只允许 group 当父节点，模型把表单当父节点时它想表达的其实是分组
        $result = $this->normalize([
            ['key' => 'frm_customer', 'name' => '客户', 'node_type' => 'form', 'module' => 'customer'],
            ['key' => 'frm_contact', 'name' => '联系人', 'node_type' => 'form', 'parent_key' => 'frm_customer', 'module' => 'customer'],
        ], ['customer']);

        $columns = $this->keyed($result);

        $this->assertSame('group', $columns['grp_customer']['node_type']);
        $this->assertSame('grp_customer', $columns['frm_contact']['parent_key']);
    }

    public function test_a_child_of_a_leaf_form_is_hoisted_to_the_nearest_group(): void
    {
        // frm_a 不被任何人当父节点，所以它保持 form；frm_b 挂在它下面属于非法
        $result = $this->normalize([
            ['key' => 'grp_sales', 'name' => '销售', 'node_type' => 'group'],
            ['key' => 'frm_a', 'name' => '订单', 'node_type' => 'form', 'parent_key' => 'grp_sales', 'module' => 'm'],
            ['key' => 'frm_b', 'name' => '订单明细', 'node_type' => 'form', 'parent_key' => 'frm_a2', 'module' => 'm'],
        ], ['m']);

        $columns = $this->keyed($result);

        // frm_a2 不存在 → 提到顶层
        $this->assertNull($columns['frm_b']['parent_key']);
        $this->assertContains('column.parent_missing', $this->codes($result));
    }

    public function test_self_parenting_is_broken(): void
    {
        $result = $this->normalize([
            ['key' => 'frm_a', 'name' => '表单A', 'node_type' => 'form', 'parent_key' => 'frm_a', 'module' => 'm'],
        ], ['m']);

        $this->assertNull($result['columns'][0]['parent_key']);
        $this->assertContains('column.parent_self', $this->codes($result));
    }

    public function test_a_parent_cycle_is_broken_instead_of_recursing_forever(): void
    {
        $result = $this->normalize([
            ['key' => 'grp_a', 'name' => '分组A', 'node_type' => 'group', 'parent_key' => 'grp_b'],
            ['key' => 'grp_b', 'name' => '分组B', 'node_type' => 'group', 'parent_key' => 'grp_a'],
            ['key' => 'frm_x', 'name' => '表单X', 'node_type' => 'form', 'parent_key' => 'grp_a', 'module' => 'm'],
            ['key' => 'frm_y', 'name' => '表单Y', 'node_type' => 'form', 'parent_key' => 'grp_b', 'module' => 'm'],
        ], ['m']);

        // 环被打断，且每个节点都还在输出里（没有被 DFS 漏掉）
        $this->assertContains('column.parent_cycle', $this->codes($result));
        $this->assertCount(4, $result['columns']);

        // 打断后必须有且只有一个根，否则还是环
        $roots = array_filter($result['columns'], fn (array $c): bool => $c['parent_key'] === null);
        $this->assertCount(1, $roots);
    }

    public function test_empty_groups_are_removed(): void
    {
        $result = $this->normalize([
            ['key' => 'grp_used', 'name' => '有内容', 'node_type' => 'group'],
            ['key' => 'grp_empty', 'name' => '空分组', 'node_type' => 'group'],
            ['key' => 'frm_x', 'name' => '表单X', 'node_type' => 'form', 'parent_key' => 'grp_used', 'module' => 'm'],
        ], ['m']);

        $keys = array_column($result['columns'], 'key');

        $this->assertNotContains('grp_empty', $keys);
        $this->assertContains('grp_used', $keys);
        $this->assertContains('column.empty_group', $this->codes($result));
    }

    public function test_nested_empty_groups_are_removed_in_one_pass(): void
    {
        $result = $this->normalize([
            ['key' => 'grp_outer', 'name' => '外层', 'node_type' => 'group'],
            ['key' => 'grp_inner', 'name' => '内层', 'node_type' => 'group', 'parent_key' => 'grp_outer'],
            ['key' => 'frm_x', 'name' => '表单X', 'node_type' => 'form', 'module' => 'm'],
        ], ['m']);

        $this->assertSame(['frm_x'], array_column($result['columns'], 'key'));
    }

    public function test_unknown_node_types_fall_back_by_whether_they_are_parents(): void
    {
        $result = $this->normalize([
            ['key' => 'weird_parent', 'name' => '奇怪的父节点', 'node_type' => 'whatever'],
            ['key' => 'weird_leaf', 'name' => '奇怪的叶子', 'node_type' => 'whatever', 'parent_key' => 'weird_parent', 'module' => 'm'],
        ], ['m']);

        $columns = $this->keyed($result);

        $this->assertSame('group', $columns['grp_weird_parent']['node_type']);
        $this->assertSame('form', $columns['frm_weird_leaf']['node_type']);
    }

    public function test_node_type_aliases_are_mapped(): void
    {
        $result = $this->normalize([
            ['key' => 'a', 'name' => '审批表单', 'node_type' => 'approval_form', 'module' => 'm'],
            ['key' => 'b', 'name' => '普通表', 'node_type' => 'table', 'module' => 'm'],
            ['key' => 'c', 'name' => '仪表盘', 'node_type' => 'dashboard', 'module' => 'm'],
        ], ['m']);

        $types = array_column($result['columns'], 'node_type');

        // dashboard 不在生成范围内，按普通表单处理
        $this->assertSame(['flow_form', 'form', 'form'], $types);
    }

    public function test_keys_are_prefixed_by_node_type_and_deduped(): void
    {
        $result = $this->normalize([
            ['key' => 'Customer Group', 'name' => '客户分组', 'node_type' => 'group'],
            ['key' => 'customer', 'name' => '客户档案', 'node_type' => 'form', 'parent_key' => 'Customer Group', 'module' => 'm'],
            ['key' => 'customer', 'name' => '客户档案二', 'node_type' => 'form', 'parent_key' => 'Customer Group', 'module' => 'm'],
        ], ['m']);

        $keys = array_column($result['columns'], 'key');

        $this->assertSame('grp_customer_group', $keys[0]);
        $this->assertSame('frm_customer', $keys[1]);
        $this->assertSame('frm_customer_2', $keys[2]);
    }

    public function test_column_keys_fit_the_client_node_id_limit(): void
    {
        // key 直接当 client_node_id 用，平台限制 64 字符
        $result = $this->normalize([
            ['key' => str_repeat('very_long_segment_', 10), 'name' => '长名字', 'node_type' => 'form', 'module' => 'm'],
        ], ['m']);

        $this->assertLessThanOrEqual(64, strlen($result['columns'][0]['key']));
    }

    public function test_missing_names_get_the_platform_default(): void
    {
        $result = $this->normalize([
            ['key' => 'a', 'name' => '', 'node_type' => 'form', 'module' => 'm'],
            ['key' => 'b', 'node_type' => 'flow_form', 'module' => 'm'],
        ], ['m']);

        $this->assertSame('未命名表单', $result['columns'][0]['name']);
        $this->assertSame('未命名流程表单', $result['columns'][1]['name']);
        $this->assertContains('column.name_empty', $this->codes($result));
    }

    public function test_a_tree_with_no_forms_is_an_error(): void
    {
        $result = $this->normalize([
            ['key' => 'grp_a', 'name' => '只有分组', 'node_type' => 'group'],
        ]);

        $errors = array_values(array_filter($result['notes'], fn (array $n): bool => $n['level'] === 'error'));

        $this->assertNotEmpty($errors);
        $this->assertSame('outline.no_forms', $errors[0]['code']);
        $this->assertNotNull($errors[0]['hint'], '错误必须带 hint，否则回灌修正时模型不知道该怎么改');
    }

    public function test_a_selected_module_with_no_form_is_an_error(): void
    {
        $result = $this->normalize([
            ['key' => 'frm_customer', 'name' => '客户', 'node_type' => 'form', 'module' => 'customer'],
        ], ['customer', 'contract', 'opportunity']);

        $errors = array_column(
            array_filter($result['notes'], fn (array $n): bool => $n['level'] === 'error'),
            'code',
        );

        $this->assertContains('outline.module_not_covered', $errors);
    }

    public function test_a_form_referencing_an_unselected_module_only_warns(): void
    {
        $result = $this->normalize([
            ['key' => 'frm_customer', 'name' => '客户', 'node_type' => 'form', 'module' => 'customer'],
            ['key' => 'frm_extra', 'name' => '额外表单', 'node_type' => 'form', 'module' => 'not_selected'],
        ], ['customer']);

        $errors = array_filter($result['notes'], fn (array $n): bool => $n['level'] === 'error');

        $this->assertSame([], $errors);
        $this->assertContains('outline.unknown_module', $this->codes($result));
    }

    public function test_duplicate_sibling_names_only_warn(): void
    {
        $result = $this->normalize([
            ['key' => 'grp', 'name' => '分组', 'node_type' => 'group'],
            ['key' => 'a', 'name' => '重名', 'node_type' => 'form', 'parent_key' => 'grp', 'module' => 'm'],
            ['key' => 'b', 'name' => '重名', 'node_type' => 'form', 'parent_key' => 'grp', 'module' => 'm'],
        ], ['m']);

        $this->assertSame([], array_filter($result['notes'], fn (array $n): bool => $n['level'] === 'error'));
        $this->assertContains('column.duplicate_name', $this->codes($result));
    }

    public function test_garbage_entries_are_skipped(): void
    {
        $result = $this->normalize([
            'not an array',
            null,
            ['key' => 'frm_ok', 'name' => '正常', 'node_type' => 'form', 'module' => 'm'],
        ], ['m']);

        $this->assertCount(1, $result['columns']);
    }
}
