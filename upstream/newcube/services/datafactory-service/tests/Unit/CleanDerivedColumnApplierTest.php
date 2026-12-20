<?php

namespace Tests\Unit;

use App\Services\Flow\CleanDerivedColumnApplier;
use PHPUnit\Framework\TestCase;

final class CleanDerivedColumnApplierTest extends TestCase
{
    public function test_apply_rank_keeps_competition_ranking(): void
    {
        $rows = [
            ['score' => 90, 'name' => 'A'],
            ['score' => 85, 'name' => 'B'],
            ['score' => 85, 'name' => 'C'],
            ['score' => 70, 'name' => 'D'],
        ];
        (new CleanDerivedColumnApplier)->apply($rows, [
            ['name' => '名次', 'type' => 'integer', 'expression' => 'score', 'calc_kind' => 'rank', 'source_field' => 'score'],
        ]);
        $this->assertSame(4, $rows[0]['名次']);
        $this->assertSame(2, $rows[1]['名次']);
        $this->assertSame(2, $rows[2]['名次']);
        $this->assertSame(1, $rows[3]['名次']);
    }

    public function test_apply_cumulative_running_sum(): void
    {
        $rows = [
            ['amt' => 10],
            ['amt' => 5],
            ['amt' => 3],
        ];
        (new CleanDerivedColumnApplier)->apply($rows, [
            ['name' => '累计', 'type' => 'decimal', 'expression' => 'amt', 'calc_kind' => 'cumulative', 'source_field' => 'amt'],
        ]);
        $this->assertSame(10.0, $rows[0]['累计']);
        $this->assertSame(15.0, $rows[1]['累计']);
        $this->assertSame(18.0, $rows[2]['累计']);
    }
}
