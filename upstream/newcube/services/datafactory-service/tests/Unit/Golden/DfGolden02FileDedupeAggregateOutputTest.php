<?php

namespace Tests\Unit\Golden;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Fixtures\Golden\GoldenFlowSeed;
use Tests\TestCase;

#[Group('golden')]
class DfGolden02FileDedupeAggregateOutputTest extends TestCase
{
    use RefreshDatabase;

    public function test_dedupe_df002_then_sum_qty_by_wo(): void
    {
        $run = GoldenFlowSeed::saveAndShape(GoldenFlowSeed::load('02'));
        $shape = $run['shape'];
        $exp = $run['fixture']['expected'];

        self::assertSame($exp['columns'], $shape['columns']);
        self::assertCount($exp['row_count'], $shape['rows']);

        $by = GoldenFlowSeed::indexBy($shape['rows'], 'wo');
        foreach ($exp['by_wo'] as $wo => $sum) {
            self::assertArrayHasKey($wo, $by);
            self::assertEqualsWithDelta($sum, (float) $by[$wo]['sum_qty'], 0.0001);
        }
    }
}
