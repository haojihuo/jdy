<?php

namespace Tests\Unit;

use App\Services\Flow\AggregateDateGroupMode;
use App\Services\Flow\AggregateResultBuilder;
use PHPUnit\Framework\TestCase;

class AggregateDateGroupModeTest extends TestCase
{
    public function test_format_value_by_mode(): void
    {
        self::assertSame('2024', AggregateDateGroupMode::formatValue('2024-05-19 12:30:45', '年'));
        self::assertSame('2024-05', AggregateDateGroupMode::formatValue('2024-05-19 12:30:45', '年-月'));
        self::assertSame('2024-05-19', AggregateDateGroupMode::formatValue('2024-05-19T12:30:45', '年-月-日'));
        self::assertSame('2024-05-19 12', AggregateDateGroupMode::formatValue('2024-05-19 12:30:45', '年-月-日 时'));
    }

    public function test_memory_aggregate_groups_by_month(): void
    {
        $builder = new AggregateResultBuilder;
        $out = $builder->build(
            [
                ['pay_time' => '2024-01-15 10:00:00', 'amt' => 10],
                ['pay_time' => '2024-01-20 11:00:00', 'amt' => 20],
                ['pay_time' => '2024-02-01 09:00:00', 'amt' => 30],
            ],
            [
                [
                    'field_code' => 'pay_time',
                    'field_name' => '付款时间',
                    'field_type' => 'datetime',
                    'sort_order' => 0,
                    'group_mode' => '年-月',
                ],
            ],
            [
                [
                    'field_code' => 'amt',
                    'field_name' => '金额',
                    'field_type' => 'decimal',
                    'aggregate_func' => 'sum',
                    'alias_code' => 'total',
                    'alias_name' => '合计',
                    'sort_order' => 0,
                ],
            ],
        );

        self::assertCount(2, $out['rows']);
        $byMonth = [];
        foreach ($out['rows'] as $row) {
            $byMonth[(string) $row['付款时间']] = (float) $row['合计'];
        }
        self::assertSame(30.0, $byMonth['2024-01']);
        self::assertSame(30.0, $byMonth['2024-02']);
    }

    public function test_sum_skips_null_and_includes_zero_and_negative(): void
    {
        $builder = new AggregateResultBuilder;
        $out = $builder->build(
            [
                ['grp' => 'g', 'amt' => 12.5],
                ['grp' => 'g', 'amt' => 0],
                ['grp' => 'g', 'amt' => null],
                ['grp' => 'g', 'amt' => ''],
                ['grp' => 'g', 'amt' => -3.14],
            ],
            [
                [
                    'field_code' => 'grp',
                    'field_name' => 'grp',
                    'field_type' => 'string',
                    'sort_order' => 0,
                ],
            ],
            [
                [
                    'field_code' => 'amt',
                    'field_name' => 'amt',
                    'field_type' => 'decimal',
                    'aggregate_func' => 'sum',
                    'alias_code' => 'total',
                    'alias_name' => 'total',
                    'sort_order' => 0,
                ],
                [
                    'field_code' => 'amt',
                    'field_name' => 'amt',
                    'field_type' => 'decimal',
                    'aggregate_func' => 'count',
                    'alias_code' => 'cnt',
                    'alias_name' => 'cnt',
                    'sort_order' => 1,
                ],
            ],
        );
        self::assertCount(1, $out['rows']);
        self::assertEqualsWithDelta(9.36, (float) $out['rows'][0]['total'], 0.0001);
        self::assertSame(4, $out['rows'][0]['cnt']);
    }
}
