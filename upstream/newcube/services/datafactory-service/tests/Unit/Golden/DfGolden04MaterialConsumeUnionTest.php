<?php

namespace Tests\Unit\Golden;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Fixtures\Golden\GoldenFlowSeed;
use Tests\TestCase;

#[Group('golden')]
class DfGolden04MaterialConsumeUnionTest extends TestCase
{
    use RefreshDatabase;

    public function test_union_all_consume_sums_m001_110_m002_55(): void
    {
        $run = GoldenFlowSeed::saveAndShape(GoldenFlowSeed::load('04'));
        $by = GoldenFlowSeed::indexBy($run['shape']['rows'], 'wo');
        $exp = $run['fixture']['expected']['by_wo'];

        foreach ($exp as $wo => $sum) {
            self::assertArrayHasKey($wo, $by, 'missing wo '.$wo);
            self::assertEqualsWithDelta($sum, (float) ($by[$wo]['sum_qty'] ?? 0), 0.0001);
        }
    }
}
