<?php

namespace Tests\Unit\Flow;

use App\Services\Flow\MultiJoinNodeConfigNormalizer;
use App\Services\Flow\MultiJoinResultBuilder;
use PHPUnit\Framework\TestCase;

class MultiJoinResultBuilderTest extends TestCase
{
    public function test_per_table_aggregate_avoids_detail_join_blowup(): void
    {
        $t1 = [
            'columns' => ['scode', 'qty'],
            'rows' => [
                ['scode' => 'S1', 'qty' => 10],
                ['scode' => 'S1', 'qty' => 5],
            ],
        ];
        $t2 = [
            'columns' => ['scode', 'in_qty'],
            'rows' => [
                ['scode' => 'S1', 'in_qty' => 3],
                ['scode' => 'S1', 'in_qty' => 4],
                ['scode' => 'S1', 'in_qty' => 1],
            ],
        ];
        $cfg = [
            'join_strategy' => 'full_dimension',
            'dimensions' => [
                [
                    'dimension_code' => 'scode',
                    'dimension_name' => 'scode',
                    'fields' => ['scode', 'scode'],
                ],
            ],
            'measures' => [
                ['branch_index' => 0, 'field' => 'qty', 'aggregate' => 'sum', 'output_field' => 'qty'],
                ['branch_index' => 1, 'field' => 'in_qty', 'aggregate' => 'sum', 'output_field' => 'in_qty'],
            ],
        ];
        $out = (new MultiJoinResultBuilder)->build([$t1, $t2], $cfg);
        self::assertSame(['scode', 'qty', 'in_qty'], $out['columns']);
        self::assertCount(1, $out['rows']);
        self::assertSame('S1', $out['rows'][0]['scode']);
        self::assertEquals(15, $out['rows'][0]['qty']);
        self::assertEquals(8, $out['rows'][0]['in_qty']);
    }

    public function test_full_dimension_keeps_keys_only_in_second_table(): void
    {
        $t1 = [
            'columns' => ['k', 'a'],
            'rows' => [['k' => 'A', 'a' => 1]],
        ];
        $t2 = [
            'columns' => ['k', 'b'],
            'rows' => [['k' => 'B', 'b' => 2]],
        ];
        $cfg = [
            'join_strategy' => 'full_dimension',
            'dimensions' => [
                ['dimension_code' => 'k', 'dimension_name' => 'k', 'fields' => ['k', 'k']],
            ],
            'measures' => [
                ['branch_index' => 0, 'field' => 'a', 'aggregate' => 'sum', 'output_field' => 'a'],
                ['branch_index' => 1, 'field' => 'b', 'aggregate' => 'sum', 'output_field' => 'b'],
            ],
        ];
        $out = (new MultiJoinResultBuilder)->build([$t1, $t2], $cfg);
        self::assertCount(2, $out['rows']);
        $by = [];
        foreach ($out['rows'] as $r) {
            $by[(string) $r['k']] = $r;
        }
        self::assertEquals(1, $by['A']['a']);
        self::assertEquals(0, $by['A']['b']);
        self::assertEquals(0, $by['B']['a']);
        self::assertEquals(2, $by['B']['b']);
    }

    public function test_left_first_drops_right_only_keys(): void
    {
        $t1 = [
            'columns' => ['k', 'a'],
            'rows' => [['k' => 'A', 'a' => 1]],
        ];
        $t2 = [
            'columns' => ['k', 'b'],
            'rows' => [['k' => 'B', 'b' => 2]],
        ];
        $cfg = [
            'join_strategy' => 'left_first',
            'dimensions' => [
                ['dimension_code' => 'k', 'dimension_name' => 'k', 'fields' => ['k', 'k']],
            ],
            'measures' => [
                ['branch_index' => 0, 'field' => 'a', 'aggregate' => 'sum', 'output_field' => 'a'],
                ['branch_index' => 1, 'field' => 'b', 'aggregate' => 'sum', 'output_field' => 'b'],
            ],
        ];
        $out = (new MultiJoinResultBuilder)->build([$t1, $t2], $cfg);
        self::assertCount(1, $out['rows']);
        self::assertSame('A', $out['rows'][0]['k']);
    }

    public function test_normalizer_rejects_missing_dimension(): void
    {
        $n = new MultiJoinNodeConfigNormalizer;
        $norm = $n->normalize(['dimensions' => [], 'measures' => []], 2);
        $errors = $n->validate($norm, 2);
        self::assertNotSame([], $errors);
    }

    public function test_duplicate_output_field_is_invalid(): void
    {
        $n = new MultiJoinNodeConfigNormalizer;
        $norm = $n->normalize([
            'dimensions' => [
                ['dimension_code' => 'qty', 'dimension_name' => 'qty', 'fields' => ['a', 'b']],
            ],
            'measures' => [
                ['branch_index' => 0, 'field' => 'x', 'aggregate' => 'sum', 'output_field' => 'qty'],
            ],
        ], 2);
        $errors = $n->validate($norm, 2);
        $hit = false;
        foreach ($errors as $e) {
            if (str_contains((string) $e, 'qty')) {
                $hit = true;
                break;
            }
        }
        self::assertTrue($hit);
        self::assertNotSame([], $errors);
    }

    public function test_omitted_measures_output_dimension_columns_only(): void
    {
        $t1 = [
            'columns' => ['scode', 'qty', 'name'],
            'rows' => [
                ['scode' => 'S1', 'qty' => 10, 'name' => 'a'],
                ['scode' => 'S1', 'qty' => 5, 'name' => 'b'],
            ],
        ];
        $t2 = [
            'columns' => ['scode', 'in_qty'],
            'rows' => [
                ['scode' => 'S1', 'in_qty' => 3],
            ],
        ];
        $cfg = [
            'dimensions' => [
                ['dimension_code' => 'scode', 'dimension_name' => 'scode', 'fields' => ['scode', 'scode']],
            ],
        ];
        $out = (new MultiJoinResultBuilder)->build([$t1, $t2], $cfg);
        self::assertSame(['scode'], $out['columns']);
        self::assertCount(1, $out['rows']);
        self::assertSame('S1', $out['rows'][0]['scode']);
        self::assertArrayNotHasKey('qty', $out['rows'][0]);
        self::assertArrayNotHasKey('in_qty', $out['rows'][0]);
        self::assertArrayNotHasKey('name', $out['rows'][0]);
    }

    public function test_formula_measure_uses_prior_metrics_and_source_labels(): void
    {
        $pick = [
            'columns' => ['scode', 'qty'],
            'rows' => [
                ['scode' => 'A', 'qty' => 10],
                ['scode' => 'A', 'qty' => 5],
            ],
        ];
        $ret = [
            'columns' => ['scode', 'ret_qty'],
            'rows' => [
                ['scode' => 'A', 'ret_qty' => 3],
            ],
        ];
        $cfg = [
            'source_labels' => ['pick_detail', 'return_detail'],
            'dimensions' => [
                ['dimension_code' => 'scode', 'dimension_name' => 'scode', 'fields' => ['scode', 'scode']],
            ],
            'measures' => [
                [
                    'kind' => 'source',
                    'output_field' => 'pick_qty',
                    'branch_index' => 0,
                    'field' => 'qty',
                    'aggregate' => 'sum',
                    'expression' => '[SUM(pick_detail.qty)]',
                ],
                [
                    'kind' => 'source',
                    'output_field' => 'ret_qty',
                    'branch_index' => 1,
                    'field' => 'ret_qty',
                    'aggregate' => 'sum',
                    'expression' => '[SUM(return_detail.ret_qty)]',
                ],
                [
                    'kind' => 'formula',
                    'output_field' => 'net_qty',
                    'branch_index' => 0,
                    'field' => '',
                    'aggregate' => 'sum',
                    'expression' => '[pick_qty]-[ret_qty]',
                ],
            ],
        ];
        $out = (new MultiJoinResultBuilder)->build([$pick, $ret], $cfg);
        self::assertSame(['scode', 'pick_qty', 'ret_qty', 'net_qty'], $out['columns']);
        self::assertCount(1, $out['rows']);
        self::assertEquals(15, $out['rows'][0]['pick_qty']);
        self::assertEquals(3, $out['rows'][0]['ret_qty']);
        self::assertEquals(12, $out['rows'][0]['net_qty']);
    }

    public function test_formula_compiles_sum_tokens_across_tables(): void
    {
        $pick = [
            'columns' => ['scode', 'qty'],
            'rows' => [
                ['scode' => 'A', 'qty' => 10],
                ['scode' => 'A', 'qty' => 5],
            ],
        ];
        $ret = [
            'columns' => ['scode', 'ret_qty'],
            'rows' => [
                ['scode' => 'A', 'ret_qty' => 4],
            ],
        ];
        $cfg = [
            'source_labels' => ['pick_detail', 'return_detail'],
            'dimensions' => [
                ['dimension_code' => 'scode', 'dimension_name' => 'scode', 'fields' => ['scode', 'scode']],
            ],
            'measures' => [
                [
                    'kind' => 'formula',
                    'output_field' => 'net_qty',
                    'branch_index' => 0,
                    'field' => '',
                    'aggregate' => 'sum',
                    'expression' => '[SUM(pick_detail.qty)]-[SUM(return_detail.ret_qty)]',
                ],
            ],
        ];
        $out = (new MultiJoinResultBuilder)->build([$pick, $ret], $cfg);
        self::assertSame(['scode', 'net_qty'], $out['columns']);
        self::assertCount(1, $out['rows']);
        self::assertEquals(11, $out['rows'][0]['net_qty']);
        self::assertArrayNotHasKey('__mj_0_sum_qty', $out['rows'][0]);
    }

    public function test_filter_empty_dims_drops_blank_keys(): void
    {
        $t1 = [
            'columns' => ['k', 'a'],
            'rows' => [
                ['k' => 'A', 'a' => 1],
                ['k' => '', 'a' => 9],
            ],
        ];
        $t2 = [
            'columns' => ['k', 'b'],
            'rows' => [['k' => 'A', 'b' => 2]],
        ];
        $cfg = [
            'filter_empty_dims' => true,
            'dimensions' => [
                ['dimension_code' => 'k', 'dimension_name' => 'k', 'fields' => ['k', 'k']],
            ],
            'measures' => [
                ['branch_index' => 0, 'field' => 'a', 'aggregate' => 'sum', 'output_field' => 'a'],
                ['branch_index' => 1, 'field' => 'b', 'aggregate' => 'sum', 'output_field' => 'b'],
            ],
        ];
        $out = (new MultiJoinResultBuilder)->build([$t1, $t2], $cfg);
        self::assertCount(1, $out['rows']);
        self::assertSame('A', $out['rows'][0]['k']);
        self::assertEquals(1, $out['rows'][0]['a']);
        self::assertEquals(2, $out['rows'][0]['b']);
    }
}
