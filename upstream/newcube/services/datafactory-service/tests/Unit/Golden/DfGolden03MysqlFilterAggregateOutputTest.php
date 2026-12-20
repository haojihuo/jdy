<?php

namespace Tests\Unit\Golden;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Fixtures\Golden\GoldenFlowSeed;
use Tests\TestCase;

#[Group('golden')]
class DfGolden03MysqlFilterAggregateOutputTest extends TestCase
{
    use RefreshDatabase;

    public function test_mysql_types_survive_not_null_filter_and_aggregate(): void
    {
        $run = GoldenFlowSeed::saveAndShape(GoldenFlowSeed::load('03'));
        $shape = $run['shape'];
        $exp = $run['fixture']['expected'];

        self::assertCount($exp['row_count'], $shape['rows']);
        $row = $shape['rows'][0] ?? [];
        self::assertSame($exp['varchar_col'], $row['varchar_col'] ?? null);
        self::assertSame($exp['date_col'], $row['date_col'] ?? null);
        self::assertSame($exp['datetime_col'], $row['datetime_col'] ?? null);
        self::assertEqualsWithDelta($exp['sum_decimal'], (float) ($row['sum_decimal'] ?? 0), 0.0001);
        self::assertSame($exp['count_int'], $row['count_int'] ?? null);
        self::assertIsNumeric($row['sum_decimal'] ?? null);
        self::assertFalse(is_string($row['sum_decimal'] ?? null));

        $byField = [];
        foreach ($run['types'] as $c) {
            $byField[(string) ($c['field'] ?? '')] = $c;
        }
        self::assertSame($exp['date_mysql'], $byField['date_col']['mysql_type'] ?? null);
        self::assertSame($exp['datetime_mysql'], $byField['datetime_col']['mysql_type'] ?? null);
        $sumType = (string) ($byField['sum_decimal']['mysql_type'] ?? '');
        self::assertTrue(
            str_starts_with($sumType, 'decimal') || $sumType === 'double',
            'sum_decimal mysql_type should stay numeric, got '.$sumType
        );
    }
}
