<?php

namespace Tests\Unit;

use App\Services\Flow\CleanFormulaReferenceValidator;
use App\Services\Flow\CleanNodeResultBuilder;
use App\Services\Flow\FormulaReferenceException;
use App\Services\Flow\MultiJoinResultBuilder;
use PHPUnit\Framework\TestCase;

class CleanFormulaReferenceValidatorTest extends TestCase
{
    public function test_exact_key_unique_label_and_duplicate_label(): void
    {
        $validator = new CleanFormulaReferenceValidator;
        $keys = ['field_3', 'field_9'];
        $labels = ['field_3' => 'amount', 'field_9' => 'amount'];

        self::assertSame(['ok' => true, 'key' => 'field_3'], $validator->classify('field_3', $keys, $labels));
        self::assertSame(
            ['ok' => true, 'key' => 'field_3'],
            $validator->classify('qty', ['field_3'], ['field_3' => 'qty']),
        );
        self::assertSame(['ok' => false, 'reason' => 'ambiguous'], $validator->classify('amount', $keys, $labels));
        self::assertSame(['ok' => false, 'reason' => 'missing'], $validator->classify('D32_MISSING', $keys, $labels));
        self::assertSame(['ok' => false, 'reason' => 'missing'], $validator->classify('field_3_old', $keys, $labels));
    }

    public function test_formula_order_and_branch_isolation(): void
    {
        $validator = new CleanFormulaReferenceValidator;
        $config = [
            'formula_fields' => [
                ['name' => 'D32_CALC', 'type' => 'decimal', 'expression' => '[field_3]*2+1', 'sort_order' => 0],
                ['name' => 'D33_CALC', 'type' => 'decimal', 'expression' => '[D32_CALC]+10', 'sort_order' => 1],
            ],
        ];
        self::assertSame([], $validator->collectForCleanConfig($config, ['field_3'], [], 'column', 'n1'));

        $early = [
            'formula_fields' => [
                ['name' => 'D32_CALC', 'type' => 'decimal', 'expression' => '[D33_CALC]+10', 'sort_order' => 0],
                ['name' => 'D33_CALC', 'type' => 'decimal', 'expression' => '[field_3]*2+1', 'sort_order' => 1],
            ],
        ];
        $errors = $validator->collectForCleanConfig($early, ['field_3'], [], 'column', 'n1');
        self::assertSame('D33_CALC', $errors[0]['invalid_field']);
        $foreign = $validator->collectForCleanConfig($config, ['other_field'], [], 'branch-b', 'b');
        self::assertSame('field_3', $foreign[0]['invalid_field']);
    }

    public function test_rank_source_must_be_exact(): void
    {
        $validator = new CleanFormulaReferenceValidator;
        $errors = $validator->collectForCleanConfig([
            'selected_fields' => [
                ['name' => 'field_3', 'source_column' => 'field_3', 'enabled' => true],
            ],
            'formula_fields' => [
                ['name' => 'rk', 'calc_kind' => 'rank', 'source_field' => 'D32_MISSING'],
            ],
        ], ['field_3'], [], 'column', 'n1');
        self::assertSame('D32_MISSING', $errors[0]['invalid_field']);
    }

    public function test_existing_values_keep_toFloatish_results(): void
    {
        $builder = new CleanNodeResultBuilder;
        $config = [
            'formula_fields' => [
                ['name' => 'D32_CALC', 'type' => 'decimal', 'expression' => '[field_3]*2+1'],
            ],
        ];
        $rows = [
            ['field_3' => null],
            ['field_3' => 1],
            ['field_3' => -1],
            ['field_3' => 0],
            ['field_3' => ''],
            ['field_3' => 'abc'],
        ];
        $out = $builder->build(['field_3'], $rows, $config, [], 'column', 'n1');
        $values = array_map(static fn (array $row) => $row['D32_CALC'], $out['rows']);
        self::assertEquals([1, 3, -1, 1, 1, 1], $values);
    }

    public function test_missing_field_is_rejected_before_output_rows(): void
    {
        $previous = [
            ['D32_CALC' => 1.0],
            ['D32_CALC' => 3.0],
            ['D32_CALC' => -1.0],
            ['D32_CALC' => 1.0],
        ];
        $kept = $previous;
        $flushCalled = false;
        try {
            (new CleanNodeResultBuilder)->build(['field_3'], [
                ['field_3' => null],
                ['field_3' => 1],
                ['field_3' => -1],
                ['field_3' => 0],
            ], [
                'formula_fields' => [
                    ['name' => 'D32_CALC', 'type' => 'decimal', 'expression' => '[D32_MISSING]*2+1'],
                ],
            ], [], 'column-setting', 'node_1');
            $flushCalled = true;
            $kept = [];
        } catch (FormulaReferenceException $e) {
            self::assertStringContainsString('D32_MISSING', $e->getMessage());
            self::assertStringContainsString('column-setting', $e->getMessage());
            self::assertStringContainsString('D32_CALC', $e->getMessage());
            self::assertStringContainsString('node_1', $e->errors[0]['node_id']);
        }
        self::assertFalse($flushCalled);
        self::assertSame($previous, $kept);
    }

    public function test_multi_join_rejects_fields_outside_join_schema(): void
    {
        $pick = ['columns' => ['scode', 'qty'], 'rows' => [['scode' => 'A', 'qty' => 10]]];
        $ret = ['columns' => ['scode', 'ret_qty'], 'rows' => [['scode' => 'A', 'ret_qty' => 4]]];
        $cfg = [
            'source_labels' => ['pick_detail', 'return_detail'],
            'dimensions' => [
                ['dimension_code' => 'scode', 'dimension_name' => 'scode', 'fields' => ['scode', 'scode']],
            ],
            'measures' => [
                [
                    'kind' => 'formula',
                    'output_field' => 'D32_CALC',
                    'expression' => '[D32_MISSING]*2+1',
                ],
            ],
        ];
        $this->expectException(FormulaReferenceException::class);
        (new MultiJoinResultBuilder)->build([$pick, $ret], $cfg, 'join-node', 'j1');
    }

    public function test_multi_join_rejects_deleted_branch_field(): void
    {
        $validator = new CleanFormulaReferenceValidator;
        $errors = $validator->collectForMultiJoinConfig([
            'source_labels' => ['pick_detail', 'return_detail'],
            'dimensions' => [
                ['dimension_code' => 'scode', 'dimension_name' => 'scode', 'fields' => ['scode', 'scode']],
            ],
            'measures' => [
                [
                    'kind' => 'formula',
                    'output_field' => 'net_qty',
                    'expression' => '[SUM(pick_detail.qty_old)]',
                ],
            ],
        ], [['scode', 'qty'], ['scode', 'ret_qty']], 'join-node', 'j1');
        self::assertSame('qty_old', $errors[0]['invalid_field']);
    }

    public function test_materialize_builds_shape_before_flush_and_publish_validates_before_version(): void
    {
        $materialize = file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/FlowOutputMaterializeService.php');
        $publish = file_get_contents(dirname(__DIR__, 2).'/app/Services/Flow/FlowPublishService.php');
        self::assertIsString($materialize);
        self::assertIsString($publish);
        $buildAt = strpos($materialize, 'buildForOutputNode');
        $flushAt = strpos($materialize, 'resultTableWriter->flush');
        self::assertNotFalse($buildAt);
        self::assertNotFalse($flushAt);
        self::assertLessThan($flushAt, $buildAt);
        $validateAt = strpos($publish, '$this->validator->validate');
        $materializeAt = strpos($publish, '$this->materialize->materialize');
        $versionAt = strpos($publish, '$flow->publish_version = $ver + 1');
        self::assertNotFalse($validateAt);
        self::assertNotFalse($materializeAt);
        self::assertNotFalse($versionAt);
        self::assertLessThan($materializeAt, $validateAt);
        self::assertLessThan($versionAt, $materializeAt);
    }
}
