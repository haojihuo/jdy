<?php

namespace Tests\Unit;

use App\Services\Flow\CleanNodeResultBuilder;
use PHPUnit\Framework\TestCase;

/**
 * 清洗节点内存构建：筛选、重命名、类型与公式列。
 */
class CleanNodeResultBuilderTest extends TestCase
{
    public function test_filter_and_rename_and_formula(): void
    {
        $b = new CleanNodeResultBuilder;
        $cols = ['语文', '数学', '姓名'];
        $rows = [
            ['语文' => 80, '数学' => 90, '姓名' => '张三'],
            ['语文' => 50, '数学' => 60, '姓名' => '李四'],
        ];
        $config = [
            'selected_fields' => [
                ['field_code' => 'name', 'name' => '学生', 'type' => 'string', 'enabled' => true, 'source_column' => '姓名'],
                ['field_code' => 'yw', 'name' => '语文分', 'type' => 'integer', 'enabled' => true, 'source_column' => '语文'],
            ],
            'formula_fields' => [
                ['name' => '总分', 'type' => 'decimal', 'expression' => '([语文]+[数学])'],
            ],
            'filters' => [
                'logic' => 'AND',
                'conditions' => [
                    ['field' => '语文', 'operator' => '>=', 'value' => '60'],
                ],
            ],
        ];
        $out = $b->build($cols, $rows, $config);
        $this->assertSame(['学生', '语文分', '总分'], $out['columns']);
        $this->assertCount(1, $out['rows']);
        $this->assertSame('张三', $out['rows'][0]['学生']);
        $this->assertSame(80, $out['rows'][0]['语文分']);
        $this->assertEqualsWithDelta(170.0, (float) $out['rows'][0]['总分'], 0.001);
    }

    public function test_year_minus_year_nested_age_formula(): void
    {
        $b = new CleanNodeResultBuilder;
        $cols = ['出生日期'];
        $rows = [
            ['出生日期' => '1995/3/20'],
        ];
        $config = [
            'selected_fields' => [
                ['field_code' => 'birth', 'name' => '出生日期', 'type' => 'string', 'enabled' => true, 'source_column' => '出生日期'],
            ],
            'formula_fields' => [
                ['name' => '年龄（岁）', 'type' => 'integer', 'expression' => 'YEAR(NOW()) - YEAR([出生日期])'],
            ],
            'filters' => ['logic' => 'AND', 'conditions' => []],
        ];
        $out = $b->build($cols, $rows, $config);
        $this->assertSame(['出生日期', '年龄（岁）'], $out['columns']);
        $expected = (int) date('Y') - 1995;
        $this->assertSame($expected, (int) $out['rows'][0]['年龄（岁）']);
    }

    public function test_concat_formula(): void
    {
        $b = new CleanNodeResultBuilder;
        $cols = ['姓名', '班级'];
        $rows = [['姓名' => '王', '班级' => '一班']];
        $config = [
            'selected_fields' => [],
            'formula_fields' => [
                ['name' => '标签', 'type' => 'string', 'expression' => "CONCAT([姓名], '-', [班级])"],
            ],
            'filters' => ['logic' => 'AND', 'conditions' => []],
        ];
        $out = $b->build($cols, $rows, $config);
        $this->assertSame(['标签'], $out['columns']);
        $this->assertSame('王-一班', $out['rows'][0]['标签']);
    }

    public function test_passthrough_when_empty_rules(): void
    {
        $b = new CleanNodeResultBuilder;
        $cols = ['a'];
        $rows = [['a' => 1]];
        $out = $b->build($cols, $rows, []);
        $this->assertSame($cols, $out['columns']);
        $this->assertSame($rows, $out['rows']);
    }

    public function test_rename_chinese_column_keeps_data(): void
    {
        $b = new CleanNodeResultBuilder;
        $cols = ['付款单号', '类型'];
        $rows = [
            ['付款单号' => 'PO001', '类型' => '应付合同付款'],
        ];
        $config = [
            'selected_fields' => [
                [
                    'field_code' => 'pay_no',
                    'name' => 'payment_order_number',
                    'type' => 'string',
                    'enabled' => true,
                    'source_column' => '付款单号',
                ],
                [
                    'field_code' => 'type_col',
                    'name' => '类型',
                    'type' => 'string',
                    'enabled' => true,
                    'source_column' => '类型',
                ],
            ],
            'formula_fields' => [],
            'filters' => ['logic' => 'AND', 'children' => []],
        ];
        $out = $b->build($cols, $rows, $config);
        $this->assertSame(['payment_order_number', '类型'], $out['columns']);
        $this->assertSame('PO001', $out['rows'][0]['payment_order_number']);
        $this->assertSame('应付合同付款', $out['rows'][0]['类型']);
    }

    public function test_string_literal_formula(): void
    {
        $b = new CleanNodeResultBuilder;
        $cols = ['付款单号'];
        $rows = [['付款单号' => 'PO001']];
        $config = [
            'selected_fields' => [],
            'formula_fields' => [
                [
                    'name' => '类型',
                    'type' => 'string',
                    'expression' => '应付合同付款',
                    'default_value' => '应付合同付款',
                ],
            ],
            'filters' => ['logic' => 'AND', 'children' => []],
        ];
        $out = $b->build($cols, $rows, $config);
        $this->assertSame(['类型'], $out['columns']);
        $this->assertSame('应付合同付款', $out['rows'][0]['类型']);
    }

    public function test_legacy_config_appends_formula_after_selected_fields(): void
    {
        $b = new CleanNodeResultBuilder;
        $cols = ['a', 'b'];
        $rows = [['a' => 1, 'b' => 2]];
        $config = [
            'selected_fields' => [
                ['field_code' => 'a', 'name' => 'a', 'type' => 'integer', 'enabled' => true, 'source_column' => 'a'],
                ['field_code' => 'b', 'name' => 'b', 'type' => 'integer', 'enabled' => true, 'source_column' => 'b'],
            ],
            'formula_fields' => [
                ['name' => 'sum_ab', 'type' => 'decimal', 'expression' => '[a]+[b]'],
            ],
            'filters' => ['logic' => 'AND', 'children' => []],
        ];
        $out = $b->build($cols, $rows, $config);
        $this->assertSame(['a', 'b', 'sum_ab'], $out['columns']);
        $this->assertEquals(3, $out['rows'][0]['sum_ab']);
    }

    public function test_sort_order_interleaves_formula_between_source_fields(): void
    {
        $b = new CleanNodeResultBuilder;
        $cols = ['name', 'qty', 'ret'];
        $rows = [['name' => 'A', 'qty' => 10, 'ret' => 3]];
        $config = [
            'selected_fields' => [
                ['field_code' => 'name', 'name' => 'name', 'type' => 'string', 'enabled' => true, 'source_column' => 'name', 'sort_order' => 0],
                ['field_code' => 'qty', 'name' => 'qty', 'type' => 'integer', 'enabled' => true, 'source_column' => 'qty', 'sort_order' => 2],
            ],
            'formula_fields' => [
                ['name' => 'net', 'type' => 'decimal', 'expression' => '[qty]-[ret]', 'sort_order' => 1],
            ],
            'filters' => ['logic' => 'AND', 'children' => []],
        ];
        $out = $b->build($cols, $rows, $config);
        $this->assertSame(['name', 'net', 'qty'], $out['columns']);
        $this->assertSame('A', $out['rows'][0]['name']);
        $this->assertEquals(7, $out['rows'][0]['net']);
        $this->assertEquals(10, $out['rows'][0]['qty']);
    }

    public function test_month_of_invalid_date_returns_zero_current_behavior(): void
    {
        $b = new CleanNodeResultBuilder;
        $cols = ['happen_at'];
        $rows = [
            ['happen_at' => '2026-01-02'],
            ['happen_at' => 'not-a-date'],
            ['happen_at' => null],
        ];
        $config = [
            'selected_fields' => [
                ['field_code' => 'happen_at', 'name' => 'happen_at', 'type' => 'date', 'enabled' => true, 'source_column' => 'happen_at'],
            ],
            'formula_fields' => [
                ['name' => 'mo', 'type' => 'integer', 'expression' => 'MONTH([happen_at])'],
            ],
            'filters' => ['logic' => 'AND', 'conditions' => []],
        ];
        $out = $b->build($cols, $rows, $config);
        $this->assertSame(1, (int) $out['rows'][0]['mo']);
        $this->assertNull($out['rows'][1]['mo']);
        $this->assertNull($out['rows'][2]['mo']);
    }

    /**
     * DF-001：产品约定 MONTH 为 1–12，非法日期与 null 应为 null，不能是 0。
     */
    public function test_month_of_invalid_or_null_date_should_be_null_df001(): void
    {
        $b = new CleanNodeResultBuilder;
        $cols = ['happen_at'];
        $rows = [
            ['happen_at' => '2026-01-02'],
            ['happen_at' => 'not-a-date'],
            ['happen_at' => null],
        ];
        $config = [
            'selected_fields' => [
                ['field_code' => 'happen_at', 'name' => 'happen_at', 'type' => 'date', 'enabled' => true, 'source_column' => 'happen_at'],
            ],
            'formula_fields' => [
                ['name' => 'mo', 'type' => 'integer', 'expression' => 'MONTH([happen_at])'],
            ],
            'filters' => ['logic' => 'AND', 'conditions' => []],
        ];
        $out = $b->build($cols, $rows, $config);
        $this->assertSame(1, $out['rows'][0]['mo']);
        $this->assertNull($out['rows'][1]['mo']);
        $this->assertNull($out['rows'][2]['mo']);
    }
}
