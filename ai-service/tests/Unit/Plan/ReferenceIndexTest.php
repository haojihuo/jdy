<?php

namespace Tests\Unit\Plan;

use App\Domain\Generation\Plan\ReferenceIndex;
use Tests\Fixtures\plan\InspectionFixture;
use Tests\TestCase;

/**
 * T-A4：引用索引每种 kind 至少一例；code → id 换算；按标签的显示字段；分支条件递归；换不出的进 unresolved。
 */
class ReferenceIndexTest extends TestCase
{
    private function edges(array $index, string $kind): array
    {
        return array_values(array_filter($index['edges'], static fn (array $e): bool => $e['kind'] === $kind));
    }

    public function test_every_kind_is_extracted(): void
    {
        $index = ReferenceIndex::of(InspectionFixture::base());

        foreach (['select_data', 'carry', 'display', 'subform', 'formula', 'approval_field_perm', 'approval_member', 'approval_condition', 'data_flow_source', 'data_flow_field', 'print_field', 'dashboard'] as $kind) {
            $this->assertNotSame([], $this->edges($index, $kind), "缺 {$kind}");
        }

        $select = $this->edges($index, 'select_data')[0];
        $this->assertSame(['col_fix', 'fld_fix_inspect'], [$select['user']['form'], $select['user']['field']]);
        $this->assertSame(['col_inspect', null], [$select['target']['form'], $select['target']['field']]);
        $this->assertTrue($select['cross_form']);

        // 带入：user = 本单 targetFieldId，target = 对方 sourceFieldId，via = 选择数据字段
        $carry = array_values(array_filter($this->edges($index, 'carry'), static fn (array $e): bool => $e['user']['field'] === 'fld_fix_remark'))[0];
        $this->assertSame(['form' => 'col_inspect', 'field' => 'fld_ins_remark'], $carry['target']);
        $this->assertSame(['form' => 'col_fix', 'field' => 'fld_fix_inspect'], $carry['via']);
        $this->assertSame('blueprint', $carry['source']);
        $this->assertStringContainsString('巡检备注', $carry['label']);

        // 显示字段按标签折叠匹配
        $display = $this->edges($index, 'display')[0];
        $this->assertSame('fld_ins_no', $display['target']['field']);

        $this->assertSame('fld_ins_items', $this->edges($index, 'subform')[0]['target']['field']);
        $this->assertSame(['fld_fix_total', 'fld_fix_cost'], [$this->edges($index, 'formula')[0]['user']['field'], $this->edges($index, 'formula')[0]['target']['field']]);
        $this->assertSame('fld_fix_owner', $this->edges($index, 'approval_member')[0]['target']['field']);

        // 分支条件在 branches 里，children 里还有一个节点（递归）
        $cond = $this->edges($index, 'approval_condition')[0];
        $this->assertSame(['br_1', 'fld_fix_cost'], [$cond['user']['node'], $cond['target']['field']]);

        // 报表、打印按 code → id
        $dfFields = array_column(array_column($this->edges($index, 'data_flow_field'), 'target'), 'field');
        $this->assertEqualsCanonicalizing(['fld_ins_store', 'fld_ins_no'], $dfFields);
        $this->assertSame('df:inspect_stats', $this->edges($index, 'data_flow_source')[0]['user']['form']);
        $this->assertSame('inspect_stats', $this->edges($index, 'data_flow_source')[0]['user']['data_flow']);
        $this->assertEqualsCanonicalizing(['fld_ins_store', 'fld_ins_remark'], array_column(array_column($this->edges($index, 'print_field'), 'target'), 'field'));
        $this->assertSame(['col_inspect', 'fld_ins_no'], [$this->edges($index, 'dashboard')[0]['target']['form'], $this->edges($index, 'dashboard')[0]['target']['field']]);

        $this->assertSame('fld_ins_remark', $index['code_to_id']['col_inspect']['remark']);
        $this->assertSame('巡检单', $index['forms']['col_inspect']['name']);
        $this->assertSame('report', $index['forms']['df:inspect_stats']['node_type']);
    }

    public function test_what_cannot_be_resolved_is_kept_in_unresolved(): void
    {
        $index = ReferenceIndex::of(InspectionFixture::base());
        $what = implode("\n", array_column($index['unresolved'], 'what'));

        $this->assertStringContainsString('ghost', $what);
        $this->assertStringContainsString('不存在的项', $what);
    }

    public function test_edge_ids_are_stable_between_before_and_after(): void
    {
        $before = ReferenceIndex::of(InspectionFixture::base());
        $after = ReferenceIndex::of(InspectionFixture::candidate());
        $id = static fn (array $idx): array => array_column(array_filter($idx['edges'], static fn (array $e): bool => $e['kind'] === 'carry' && $e['user']['field'] === 'fld_fix_store'), 'id');

        $this->assertSame(array_values($id($before)), array_values($id($after)));
        $this->assertMatchesRegularExpression('/^e_[0-9a-f]{6}$/', $id($before)[array_key_first($id($before))]);
    }

    public function test_users_and_targets_and_platform_merge(): void
    {
        $index = ReferenceIndex::of(InspectionFixture::base());

        $users = ReferenceIndex::usersOf($index, 'col_inspect', 'fld_ins_remark');
        $this->assertEqualsCanonicalizing(['carry', 'print_field'], array_column($users, 'kind'));
        $this->assertNotSame([], ReferenceIndex::targetsOf($index, 'col_fix', 'fld_fix_remark'));

        $merged = ReferenceIndex::merge($index, [[
            'kind' => 'carry', 'cross_form' => true,
            'user' => ['form' => 'col_fix', 'field' => 'fld_fix_owner', 'node' => null, 'data_flow' => null, 'print' => null],
            'target' => ['form' => 'col_inspect', 'field' => 'fld_ins_due'], 'via' => null, 'label' => 'x',
        ]]);
        $this->assertCount(count($index['edges']) + 1, $merged['edges']);
        $this->assertSame('platform', end($merged['edges'])['source']);
    }
}
