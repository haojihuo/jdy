<?php

namespace Tests\Feature;

use App\Jdy2\RowValue;
use App\Jdy2\SubformRows;
use Tests\TestCase;

/** jdy2 overlay（RT2-N4）：子表行的写入规矩，纯逻辑。读来源记录的部分见 product/fix-handoff/XB-表单数据.md 的真库链路 */
class Jdy2SubformRowsTest extends TestCase
{
    private static function schema(): array
    {
        $c = static fn (string $id, string $type = 'input_text', array $x = []): array => ['id' => $id, 'code' => 'c_'.$id, 'type' => $type, 'label' => '列'.$id, 'parentId' => 'sf'] + $x;

        return [
            ['id' => 'f1', 'code' => 'name', 'type' => 'input_text', 'label' => '名称'],
            ['id' => 'sf', 'code' => 'lines', 'type' => 'subform', 'label' => '明细'],
            $c('qty', 'number'), $c('note'), $c('sn', 'serial_number'), $c('price', 'number', ['readonly' => true]),
            $c('fix', 'number', ['readonly' => true, 'specialSettings' => ['defaultMode' => 'custom', 'defaultValue' => '3']]),
            $c('sum', 'number', ['readonly' => true, 'specialSettings' => ['defaultMode' => 'formula', 'defaultFormulaText' => '[列qty]*2']]),
            $c('link', 'input_text', ['readonly' => true, 'specialSettings' => ['defaultMode' => 'linkage', 'defaultLinkage' => ['sourceSystemId' => 1, 'sourceColumnId' => 2, 'sourceFieldId' => 'x', 'filters' => [['targetFieldId' => 'note']]]]]),
            $c('hide', 'input_text', ['visible' => false]),
        ];
    }

    private static function create(array $rows, bool $generated = false): array
    {
        return SubformRows::create(1, 1, self::schema(), ['name' => 'a'], ['sf' => $rows], $generated)[1]['sf'];
    }

    private static function update(array $old, array $rows, ?array $granted = null, array $root = []): array
    {
        return SubformRows::update(1, 1, self::schema(), ['name' => 'a'], static fn (): array => ['sf' => $old], $root, ['sf' => $rows], $granted)[1]['sf'];
    }

    public function test_new_row_follows_the_same_rules_as_the_main_form(): void
    {
        $row = ['c_qty' => 1, 'c_sn' => 'F', 'sn' => 'F', '列sn' => 'F', 'c_price' => 9, 'price' => 9, 'c_fix' => 99, 'c_sum' => 2, 'c_link' => 'L'];
        $out = self::create([$row])[0];
        unset($out['列sn']); // 没有配名称，显示文字不是它的键
        $this->assertEquals(['c_qty' => 1, 'c_fix' => 3, 'c_sum' => 2, 'c_link' => 'L'], $out);
        $this->assertSame(['c_qty' => 1, 'c_price' => 9], self::create([['c_qty' => 1, 'c_price' => 9, 'c_sn' => 'F']], true)[0]);
    }

    public function test_subform_is_stored_under_its_id_and_unknown_is_refused(): void
    {
        [$root, $subs] = SubformRows::create(1, 1, self::schema(), ['name' => 'a', 'lines' => [['c_qty' => 9]], '_subforms' => ['sf' => []]], ['lines' => [['c_qty' => 1, 'c_sn' => 'F']], 'ghost' => []]);
        $this->assertSame([['name' => 'a'], ['sf' => [['c_qty' => 1]]]], [$root, $subs]);
        foreach ([['ghost' => [['a' => 1]]], ['sf' => [['c_qty' => 1]], 'lines' => [['c_qty' => 2]]], ['sf' => [[1, 2]]]] as $bad) {
            try {
                SubformRows::create(1, 1, self::schema(), [], $bad);
                $this->fail('应当拒绝');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function test_edit_keeps_stored_values_through_reorder_delete_and_insert(): void
    {
        $old = [];
        foreach ([1, 2, 3] as $n) {
            $old[] = ['c_qty' => $n, 'c_note' => 'n'.$n, 'c_sn' => 'S'.$n, 'c_price' => $n * 10, 'c_hide' => 'h'.$n];
        }
        $this->assertEquals($old, self::update($old, $old));
        $forged = array_map(static fn (array $r): array => ['c_sn' => 'F', 'c_price' => 1] + $r, $old);
        $this->assertEquals($old, self::update($old, $forged));
        // 换顺序、删一行、改别的列，同时造假
        $out = self::update($old, [['c_qty' => 30] + $forged[2], $forged[0]]);
        $this->assertSame([['S3', 30], ['S1', 10]], array_map(static fn (array $r): array => [$r['c_sn'], $r['c_price']], $out));
        // 页面不带流水号和隐藏列
        $sent = array_map(static fn (array $r): array => array_diff_key($r, ['c_sn' => 1, 'c_hide' => 1]), $old);
        $this->assertEquals([$old[1], $old[2]], self::update($old, [$sent[1], $sent[2]]));
        // 删掉最后一行再加一行：新行不继承
        $out = self::update($old, [$sent[0], $sent[1], ['c_qty' => 7, 'c_note' => '新', 'c_price' => '']]);
        $this->assertSame([7, '新', false, false], [$out[2]['c_qty'], $out[2]['c_note'], isset($out[2]['c_sn']), isset($out[2]['c_hide'])]);
        $this->assertTrue(RowValue::blank($out[2]['c_price'] ?? null));
    }

    public function test_only_one_free_column_changed_in_place_is_an_edit(): void
    {
        $old = [['c_qty' => 1, 'c_sn' => 'S1', 'c_hide' => 'h']];
        $this->assertEquals([['c_qty' => 2, 'c_sn' => 'S1', 'c_hide' => 'h']], self::update($old, [['c_qty' => 2]]));
    }

    public function test_dynamic_defaults_move_only_with_their_source(): void
    {
        $old = [['c_qty' => 1, 'c_note' => 'a', 'c_sum' => 2, 'c_link' => 'La']];
        $this->assertEquals($old, self::update($old, [['c_sum' => 99, 'c_link' => 'X'] + $old[0]]));
        $this->assertEquals([['c_qty' => 1, 'c_note' => 'b', 'c_sum' => 2, 'c_link' => 'Lb']], self::update($old, [['c_note' => 'b', 'c_sum' => 99, 'c_link' => 'Lb'] + $old[0]]));
    }

    public function test_approver_changes_only_granted_columns(): void
    {
        $old = [['c_qty' => 1, 'c_note' => 'a', 'c_sn' => 'S1', 'c_price' => 10]];
        $out = self::update($old, [['c_qty' => 5, 'c_note' => 'b', 'c_sn' => 'F', 'c_price' => 20], ['c_qty' => 6, 'c_note' => 'x', 'c_price' => 30]], ['sf', 'qty', 'price', 'sn']);
        $this->assertEquals(['c_qty' => 5, 'c_note' => 'a', 'c_sn' => 'S1', 'c_price' => 20], $out[0]);
        $this->assertEquals(['c_qty' => 6, 'c_price' => 30], $out[1]);
    }

    public function test_trusted_restore_writes_the_snapshot_as_is(): void
    {
        $rows = [['c_qty' => 1, 'c_sn' => 'S1', 'c_price' => 10]];
        $this->assertSame($rows, SubformRows::trusted(static fn (): array => self::update([], $rows)));
        $this->assertSame([['c_qty' => 1]], self::update([], $rows));
    }

    public function test_approver_keys_are_unified_before_the_grant_is_applied(): void
    {
        $schema = self::schema();
        $schema[] = ['id' => 'named', 'code' => '', 'name' => '备注列', 'type' => 'input_text', 'parentId' => 'sf'];
        $this->assertEquals(['sf' => [['c_qty' => 2, 'named' => 'x', 'junk' => 1]]], SubformRows::keyed($schema, ['lines' => [['qty' => 2, '备注列' => 'x', 'junk' => 1]]]));
        $this->assertNull(SubformRows::keyed($schema, null));
        $this->expectException(\InvalidArgumentException::class);
        SubformRows::keyed($schema, ['没有' => [['c_qty' => 1]]]);
    }

    public function test_row_value(): void
    {
        foreach ([[1, '1.00'], ['', null], [[], null], [['id' => 3, 'name' => 'a'], ['id' => '3']], ['{"mongoInstanceId":"x"}', ['mongoInstanceId' => 'x']], [0.5, '0.50']] as [$a, $b]) {
            $this->assertTrue(RowValue::same($a, $b));
        }
        foreach ([['007', 7], ['a', 'b'], [0, null], [['a' => 1], ['a' => 2]], ['123456789012345678', '123456789012345679']] as [$a, $b]) {
            $this->assertFalse(RowValue::same($a, $b));
        }
    }
}
