<?php

namespace Tests\Unit\Jdy2History;

use App\Jdy2History\HistoryDiffer;
use PHPUnit\Framework\TestCase;

/**
 * jdy2 overlay 新增测试（第四波 Z3）：差异计算（纯函数，不连库）。
 * 跑法（forms-service 目录）：php vendor/bin/phpunit tests/Unit/Jdy2History
 */
class HistoryDifferTest extends TestCase
{
    private const SCHEMA = [
        ['id' => 'f_name', 'code' => 'name', 'type' => 'input_text', 'label' => '名称'],
        ['id' => 'f_qty', 'code' => 'qty', 'type' => 'number', 'label' => '数量'],
        ['id' => 'f_files', 'code' => 'files', 'type' => 'attachment', 'label' => '附件'],
        ['id' => 'f_who', 'code' => 'who', 'type' => 'member_picker', 'label' => '负责人'],
        ['id' => 'sf', 'code' => 'lines', 'type' => 'subform', 'label' => '明细'],
        ['id' => 'c_price', 'code' => 'price', 'type' => 'number', 'label' => '单价', 'parentId' => 'sf'],
    ];

    private function differ(int $max = 2000): HistoryDiffer
    {
        return new HistoryDiffer(self::SCHEMA, $max, 200);
    }

    public function test_only_changed_fields_with_label_and_type(): void
    {
        $c = $this->differ()->rootChanges(['name' => 'a', 'qty' => 1], ['name' => 'b', 'qty' => 1]);
        $this->assertCount(1, $c);
        $this->assertSame(['code' => 'name', 'label' => '名称', 'type' => 'input_text', 'before' => 'a', 'after' => 'b'], $c[0]);
    }

    public function test_equivalent_values_are_not_changes(): void
    {
        $d = $this->differ();
        $this->assertSame([], $d->rootChanges(
            ['qty' => '12', 'name' => ' x ', 'empty' => '', 'arr' => [], 'who' => ['name' => '张三', 'id' => 5], '_subforms' => 1],
            ['qty' => 12.0, 'name' => 'x', 'empty' => null, 'who' => ['id' => 5, 'name' => '张三'], '_subforms' => 2],
        ));
    }

    public function test_attachment_stores_names_and_count_only(): void
    {
        $c = $this->differ()->rootChanges(
            ['files' => []],
            ['files' => [['name' => '合同.pdf', 'url' => 'https://oss/x/secret-token-1'], ['name' => 'b.png', 'url' => 'https://oss/y']]],
        );
        $this->assertSame(['files' => 2, 'names' => ['合同.pdf', 'b.png']], $c[0]['after']);
        $this->assertNull($c[0]['before']);
        $this->assertStringNotContainsString('secret-token', json_encode($c));
    }

    public function test_long_values_are_truncated_and_marked(): void
    {
        $c = $this->differ(10)->rootChanges(['name' => 'short'], ['name' => str_repeat('长', 30)]);
        $this->assertSame(str_repeat('长', 10), $c[0]['after']);
        $this->assertTrue($c[0]['after_truncated']);
        $this->assertArrayNotHasKey('before_truncated', $c[0]);
    }

    public function test_unknown_code_uses_code_as_label(): void
    {
        $c = $this->differ()->rootChanges(['gone' => 1], []);
        $this->assertSame('gone', $c[0]['label']);
        $this->assertSame(1, $c[0]['before']);
        $this->assertNull($c[0]['after']);
    }

    public function test_subform_rows_paired_by_id_then_position(): void
    {
        $before = ['sf' => [
            ['id' => 'L1', 'values' => ['price' => 1]],
            ['id' => 'L2', 'values' => ['price' => 2]],
            ['id' => 'L3', 'values' => ['price' => 3]],
        ]];
        // L2 改价、L3 删除、新增一行
        $after = ['sf' => [
            ['id' => 'L1', 'values' => ['price' => 1]],
            ['id' => 'L2', 'values' => ['price' => 20]],
        ]];
        $s = $this->differ()->subformChanges($before, $after);
        $this->assertCount(1, $s);
        $this->assertSame('明细', $s[0]['label']);
        $this->assertSame('lines', $s[0]['code']);
        $this->assertSame(1, $s[0]['modified']);
        $this->assertSame(1, $s[0]['removed']);
        $this->assertSame([3], $s[0]['removed_rows']);
        $this->assertSame(0, $s[0]['added']);
        $this->assertSame(2, $s[0]['cells'][0]['row']);
        $this->assertSame('单价', $s[0]['cells'][0]['label']);
        $this->assertSame(2, $s[0]['cells'][0]['before']);
        $this->assertSame(20, $s[0]['cells'][0]['after']);
    }

    public function test_full_replace_with_new_ids_pairs_by_position(): void
    {
        $before = ['sf' => [['id' => 'A', 'values' => ['price' => 1]], ['id' => 'B', 'values' => ['price' => 2]]]];
        $after = ['sf' => [['id' => 'X', 'values' => ['price' => 1]], ['id' => 'Y', 'values' => ['price' => 2]], ['id' => 'Z', 'values' => ['price' => 9]]]];
        $s = $this->differ()->subformChanges($before, $after);
        $this->assertSame(0, $s[0]['modified']);
        $this->assertSame([3], $s[0]['added_rows']);
        // 整表原样重存（id 全换、值不变）不算变化
        $this->assertSame([], $this->differ()->subformChanges($before, ['sf' => [['id' => 'P', 'values' => ['price' => '1']], ['id' => 'Q', 'values' => ['price' => 2]]]]));
    }

    public function test_cell_budget_is_capped(): void
    {
        $rows = static fn (int $v): array => array_map(static fn (int $i): array => ['id' => 'r'.$i, 'values' => ['price' => $v + $i]], range(1, 5));
        $d = new HistoryDiffer(self::SCHEMA, 2000, 3);
        $s = $d->subformChanges(['sf' => $rows(0)], ['sf' => $rows(100)]);
        $this->assertCount(3, $s[0]['cells']);
        $this->assertSame(2, $s[0]['cells_omitted']);
        $this->assertSame(5, $s[0]['modified']);
    }

    public function test_count_only_summary(): void
    {
        $s = $this->differ()->subformCountChanges(['sf' => 3000], ['sf' => 3002]);
        $this->assertSame(2, $s[0]['added']);
        $this->assertTrue($s[0]['counts_only']);
        $this->assertSame([], $this->differ()->subformCountChanges(['sf' => 5], ['sf' => 5]));
    }
}
