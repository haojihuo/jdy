<?php

namespace Tests\Unit\Golden;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Fixtures\Golden\GoldenFlowSeed;
use Tests\TestCase;

#[Group('golden')]
class DfGolden05MultiJoinOutputTest extends TestCase
{
    use RefreshDatabase;

    public function test_full_dimension_multi_join_then_field_output(): void
    {
        $run = GoldenFlowSeed::saveAndShape(GoldenFlowSeed::load('05'));
        $shape = $run['shape'];
        $exp = $run['fixture']['expected'];

        self::assertSame($exp['columns'], $shape['columns']);
        self::assertCount($exp['row_count'], $shape['rows']);

        $by = GoldenFlowSeed::indexBy($shape['rows'], 'wo');
        foreach ($exp['by_wo'] as $wo => $cells) {
            self::assertArrayHasKey($wo, $by, 'missing wo '.$wo);
            self::assertSame($cells['qty'], $by[$wo]['qty']);
            self::assertSame($cells['flag'], $by[$wo]['flag']);
        }
    }
}
