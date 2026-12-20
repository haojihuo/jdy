<?php

namespace Tests\Unit;

use App\Services\Flow\UnionResultBuilder;
use PHPUnit\Framework\TestCase;

class UnionResultBuilderPostProcessTest extends TestCase
{
    public function test_pick_cell_matches_case_insensitive_key(): void
    {
        $b = new UnionResultBuilder;
        $shapes = [
            [
                'columns' => ['Amount'],
                'rows' => [['amount' => 100]],
            ],
        ];
        $maps = [
            ['output_key' => '金额', 'branch_fields' => ['amount']],
        ];
        $out = $b->build($shapes, $maps);
        self::assertSame(100, $out['rows'][0]['金额']);
    }

    public function test_empty_string_fill_for_missing_mapped_value(): void
    {
        $b = new UnionResultBuilder;
        $shapes = [
            [
                'columns' => ['a'],
                'rows' => [['a' => null]],
            ],
        ];
        $maps = [
            ['output_key' => 'a', 'branch_fields' => ['a']],
        ];
        $out = $b->build($shapes, $maps, ['empty_fill' => 'empty_string']);
        self::assertSame('', $out['rows'][0]['a']);
    }

    public function test_dedupe_keeps_first_row_by_output_columns(): void
    {
        $b = new UnionResultBuilder;
        $shapes = [
            [
                'columns' => ['id', 'name'],
                'rows' => [
                    ['id' => '1', 'name' => 'A'],
                    ['id' => '1', 'name' => 'B'],
                ],
            ],
        ];
        $maps = [
            ['output_key' => 'id', 'branch_fields' => ['id']],
            ['output_key' => 'name', 'branch_fields' => ['name']],
        ];
        $out = $b->build($shapes, $maps, [
            'dedupe_enabled' => true,
            'dedupe_fields' => ['id'],
        ]);
        self::assertCount(1, $out['rows']);
        self::assertSame('A', $out['rows'][0]['name']);
    }

    public function test_union_all_keeps_duplicate_spec_rows_and_null_fill(): void
    {
        $b = new UnionResultBuilder;
        $shapes = [
            [
                'columns' => ['amt', 'wo'],
                'rows' => [
                    ['amt' => 12.5, 'wo' => "\u{5de5}\u{5355}A"],
                    ['amt' => 12.5, 'wo' => "\u{5de5}\u{5355}A"],
                ],
            ],
            [
                'columns' => ['amt'],
                'rows' => [
                    ['amt' => null],
                ],
            ],
        ];
        $maps = [
            ['output_key' => 'amt', 'branch_fields' => ['amt', 'amt']],
            ['output_key' => 'wo', 'branch_fields' => ['wo', '']],
        ];
        $out = $b->build($shapes, $maps);
        self::assertCount(3, $out['rows']);
        self::assertSame(12.5, $out['rows'][0]['amt']);
        self::assertSame(12.5, $out['rows'][1]['amt']);
        self::assertNull($out['rows'][2]['amt']);
        self::assertNull($out['rows'][2]['wo']);
    }

    public function test_unmapped_column_uses_empty_string_fill(): void
    {
        $b = new UnionResultBuilder;
        $shapes = [
            [
                'columns' => ['key', 'title', 'num'],
                'rows' => [
                    ['key' => 'H24-DF-DATES-1230', 'title' => 'kept', 'num' => 0],
                ],
            ],
            [
                'columns' => ['title', 'num'],
                'rows' => [
                    ['title' => 'branch-2', 'num' => 1],
                ],
            ],
        ];
        $maps = [
            ['output_key' => 'D27_KEY', 'branch_fields' => ['key', '']],
            ['output_key' => 'D27_TITLE', 'branch_fields' => ['title', 'title']],
            ['output_key' => 'D27_NUM', 'branch_fields' => ['num', 'num']],
        ];

        $filled = $b->build($shapes, $maps, ['empty_fill' => 'empty_string']);
        self::assertCount(2, $filled['rows']);
        self::assertSame('H24-DF-DATES-1230', $filled['rows'][0]['D27_KEY']);
        self::assertSame(0, $filled['rows'][0]['D27_NUM']);
        self::assertSame('', $filled['rows'][1]['D27_KEY']);
        self::assertSame('branch-2', $filled['rows'][1]['D27_TITLE']);
        self::assertSame(1, $filled['rows'][1]['D27_NUM']);

        $defaultFill = $b->build($shapes, $maps);
        self::assertNull($defaultFill['rows'][1]['D27_KEY']);
        self::assertSame('H24-DF-DATES-1230', $defaultFill['rows'][0]['D27_KEY']);
        self::assertSame(0, $defaultFill['rows'][0]['D27_NUM']);
    }
}
