<?php

namespace Tests\Unit\Golden;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Fixtures\Golden\GoldenFlowSeed;
use Tests\TestCase;

#[Group('golden')]
class DfGolden01CubeFilterCleanOutputTest extends TestCase
{
    use RefreshDatabase;

    public function test_cube_keys_filter_qty_10_keeps_m001_m004_and_integer_net(): void
    {
        $run = GoldenFlowSeed::saveAndShape(GoldenFlowSeed::load('01'));
        $fx = $run['fixture'];
        $shape = $run['shape'];
        $exp = $fx['expected'];

        self::assertSame($exp['columns'], $shape['columns']);
        self::assertCount($exp['row_count'], $shape['rows']);

        $by = GoldenFlowSeed::indexBy($shape['rows'], 'wo');
        foreach ($exp['absent_wo'] as $wo) {
            self::assertArrayNotHasKey($wo, $by);
        }
        foreach ($exp['by_wo'] as $wo => $cells) {
            self::assertArrayHasKey($wo, $by);
            self::assertSame($cells['qty'], $by[$wo]['qty']);
            self::assertSame($cells['net'], $by[$wo]['net']);
            self::assertIsInt($by[$wo]['qty']);
            self::assertIsInt($by[$wo]['net']);
        }

        $qtyType = collect($run['types'])->first(
            fn ($c) => ($c['field'] ?? '') === 'qty' || ($c['label'] ?? '') === 'qty'
        );
        self::assertIsArray($qtyType);
        self::assertTrue(str_starts_with((string) $qtyType['mysql_type'], $exp['qty_mysql_prefix']));
    }
}
