<?php

namespace Tests\Unit;

use App\Services\DataFactory\Cube\CubeFieldTypeMapper;
use PHPUnit\Framework\TestCase;

class CubeFieldTypeMapperTest extends TestCase
{
    public function test_skips_layout_and_emits_subform_children(): void
    {
        $mapper = new CubeFieldTypeMapper;
        $fields = $mapper->flattenFields([
            ['id' => 't1', 'type' => 'tabs', 'code' => 'tabs', 'label' => 'Tabs', 'order' => 1],
            ['id' => 'f1', 'type' => 'input_text', 'code' => 'material_name', 'label' => 'Material', 'order' => 2],
            ['id' => 'sf', 'type' => 'subform', 'code' => 'lines', 'label' => 'Lines', 'order' => 3],
            ['id' => 'sf_qty', 'type' => 'number', 'code' => 'qty', 'label' => 'Qty', 'parentId' => 'sf', 'order' => 4],
            ['id' => 'f2', 'type' => 'number', 'code' => 'receive_qty', 'label' => 'Qty2', 'order' => 5],
        ]);

        $codes = array_column($fields, 'field_code');
        self::assertSame(['material_name', 'lines__qty', 'receive_qty'], $codes);
        self::assertSame('string', $fields[0]['field_type']);
        self::assertSame('main', $fields[0]['table_type']);
        self::assertSame('sub', $fields[1]['table_type']);
        self::assertSame('qty', $fields[1]['original_name']);
        self::assertSame('sf', $fields[1]['subform_id']);
        self::assertSame('lines', $fields[1]['subform_code']);
        self::assertSame('Lines', $fields[1]['subform_name']);
        self::assertSame('number', $fields[1]['field_type']);
        self::assertSame('number', $fields[2]['field_type']);
        self::assertSame('main', $fields[2]['table_type']);
    }

    public function test_maps_cube_controls_and_date_time_format(): void
    {
        $mapper = new CubeFieldTypeMapper;
        self::assertSame('string', $mapper->mapFieldType('input_text'));
        self::assertSame('text', $mapper->mapFieldType('textarea'));
        self::assertSame('text', $mapper->mapFieldType('rich_text'));
        self::assertSame('number', $mapper->mapFieldType('number'));
        self::assertSame('date', $mapper->mapFieldType('date_time'));
        self::assertSame('date', $mapper->mapFieldType('date_time', 'YYYY-MM-DD'));
        self::assertSame('datetime', $mapper->mapFieldType('date_time', 'YYYY-MM-DD HH:mm:ss'));
        self::assertSame('json', $mapper->mapFieldType('attachment'));
        self::assertSame('json', $mapper->mapFieldType('date_range'));
        self::assertSame('string', $mapper->mapFieldType('member_picker'));
        self::assertSame('json', $mapper->mapFieldType('member_multi'));

        $fields = $mapper->flattenFields([
            [
                'id' => 'd1',
                'type' => 'date_time',
                'code' => 'happen_at',
                'label' => 'When',
                'order' => 1,
                'specialSettings' => ['format' => 'YYYY-MM-DD HH:mm'],
            ],
        ]);
        self::assertSame('datetime', $fields[0]['field_type']);
    }

    public function test_flatten_member_dept_attachment(): void
    {
        $mapper = new CubeFieldTypeMapper;
        self::assertSame('Alice', $mapper->flattenCell(['id' => 'u1', 'name' => 'Alice']));
        self::assertSame('DeptA', $mapper->flattenCell(['id' => 9, 'name' => 'DeptA']));
        self::assertSame('Alice'."\u{3001}".'Bob', $mapper->flattenCell([
            ['id' => 'u1', 'name' => 'Alice'],
            ['id' => 'u2', 'name' => 'Bob'],
        ]));
        self::assertSame('a.pdf', $mapper->flattenCell([['name' => 'a.pdf', 'size' => 12]]));
        self::assertSame(12, $mapper->flattenCell(12));
        self::assertNull($mapper->flattenCell(null));
    }
}
