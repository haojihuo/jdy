<?php

namespace Tests\Unit;

use App\Services\DataFactory\Executors\DedupeNodeExecutor;
use PHPUnit\Framework\TestCase;

final class DedupeNodeExecutorTest extends TestCase
{
    public function test_apply_to_shape_keeps_first_by_name(): void
    {
        $ex = new DedupeNodeExecutor;
        $shape = [
            'columns' => ['姓名', '科目', '成绩'],
            'rows' => [
                ['姓名' => '张三', '科目' => '英语', '成绩' => 90],
                ['姓名' => '李四', '科目' => '英语', '成绩' => 92],
                ['姓名' => '李四', '科目' => '数学', '成绩' => 85],
                ['姓名' => '李四', '科目' => '语文', '成绩' => 91],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'dedupe_fields' => [
                ['fieldCode' => '姓名', 'fieldName' => '姓名'],
            ],
        ]);
        $this->assertSame(['姓名', '科目', '成绩'], $out['columns']);
        $this->assertCount(2, $out['rows']);
        $this->assertSame('张三', $out['rows'][0]['姓名']);
        $this->assertSame('李四', $out['rows'][1]['姓名']);
        $this->assertSame('英语', $out['rows'][1]['科目']);
    }

    public function test_apply_to_shape_multi_key(): void
    {
        $ex = new DedupeNodeExecutor;
        $shape = [
            'columns' => ['姓名', '科目'],
            'rows' => [
                ['姓名' => '李四', '科目' => '英语'],
                ['姓名' => '李四', '科目' => '数学'],
                ['姓名' => '李四', '科目' => '英语'],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'dedupe_fields' => [
                ['fieldCode' => '姓名'],
                ['fieldCode' => '科目'],
            ],
        ]);
        $this->assertCount(2, $out['rows']);
    }

    public function test_build_sql_contains_partition(): void
    {
        $ex = new DedupeNodeExecutor;
        $sql = $ex->buildSql(
            ['dedupe_fields' => [['fieldCode' => '姓名']]],
            'SELECT * FROM t1',
        );
        $this->assertStringContainsString('ROW_NUMBER()', $sql);
        $this->assertStringContainsString('`姓名`', $sql);
    }

    public function test_null_and_empty_string_share_key_zero_is_distinct(): void
    {
        $ex = new DedupeNodeExecutor;
        $name = "\u{5f20}\u{4e09}";
        $shape = [
            'columns' => ['k', 'tag'],
            'rows' => [
                ['k' => null, 'tag' => 'nul'],
                ['k' => '', 'tag' => 'empty'],
                ['k' => 0, 'tag' => 'zero'],
                ['k' => '0', 'tag' => 'zero_str'],
                ['k' => $name, 'tag' => 'cn'],
                ['k' => $name, 'tag' => 'cn_dup'],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'dedupeFields' => [['field_code' => 'k']],
        ]);
        $tags = array_column($out['rows'], 'tag');
        $this->assertSame(['nul', 'zero', 'cn'], $tags);
    }

    public function test_missing_dedupe_field_does_not_throw(): void
    {
        $ex = new DedupeNodeExecutor;
        $shape = [
            'columns' => ['field_2'],
            'rows' => [
                ['field_2' => 'A'],
                ['field_2' => 'B'],
            ],
        ];
        $out = $ex->applyToShape($shape, [
            'dedupe_fields' => [['fieldCode' => 'not_a_column']],
        ]);
        $this->assertCount(1, $out['rows']);
        $this->assertSame('A', $out['rows'][0]['field_2']);
    }
}
