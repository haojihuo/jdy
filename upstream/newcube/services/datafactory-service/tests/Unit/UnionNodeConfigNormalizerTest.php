<?php

namespace Tests\Unit;

use App\Services\Flow\UnionNodeConfigNormalizer;
use PHPUnit\Framework\TestCase;

class UnionNodeConfigNormalizerTest extends TestCase
{
    public function test_new_format_builds_branch_fields_per_result_key(): void
    {
        $n = new UnionNodeConfigNormalizer;
        $cfg = [
            'result_fields' => [
                ['id' => '1', 'key' => '学号'],
                ['id' => '2', 'key' => '班级'],
            ],
            'source_mappings' => [
                [
                    'branch_index' => 0,
                    'field_map' => ['学号' => '学号', '班级' => ''],
                ],
                [
                    'branch_index' => 1,
                    'field_map' => ['学号' => '学号', '班级' => '班级'],
                ],
            ],
        ];
        $norm = $n->toNormMaps($cfg, 2);
        self::assertCount(2, $norm);
        self::assertSame('学号', $norm[0]['output_key']);
        self::assertSame(['学号', '学号'], $norm[0]['branch_fields']);
        self::assertSame('班级', $norm[1]['output_key']);
        self::assertSame(['', '班级'], $norm[1]['branch_fields']);
    }

    public function test_legacy_union_column_mappings_still_works(): void
    {
        $n = new UnionNodeConfigNormalizer;
        $cfg = [
            'union_column_mappings' => [
                ['output_key' => 'a', 'branch_fields' => ['x', 'y']],
            ],
        ];
        $norm = $n->toNormMaps($cfg, 2);
        self::assertCount(1, $norm);
        self::assertSame('a', $norm[0]['output_key']);
        self::assertSame(['x', 'y'], $norm[0]['branch_fields']);
    }

    public function test_camel_case_result_fields_and_source_mappings(): void
    {
        $n = new UnionNodeConfigNormalizer;
        $cfg = [
            'resultFields' => [
                ['key' => 'amt'],
            ],
            'sourceMappings' => [
                ['branchIndex' => 0, 'fieldMap' => ['amt' => 'amt']],
                ['branchIndex' => 1, 'fieldMap' => ['amt' => 'amount']],
            ],
        ];
        $norm = $n->toNormMaps($cfg, 2);
        self::assertCount(1, $norm);
        self::assertSame('amt', $norm[0]['output_key']);
        self::assertSame(['amt', 'amount'], $norm[0]['branch_fields']);
    }

    public function test_camel_case_legacy_union_column_mappings(): void
    {
        $n = new UnionNodeConfigNormalizer;
        $cfg = [
            'unionColumnMappings' => [
                ['outputKey' => 'a', 'branchFields' => ['x', 'y']],
            ],
        ];
        $norm = $n->toNormMaps($cfg, 2);
        self::assertSame('a', $norm[0]['output_key']);
        self::assertSame(['x', 'y'], $norm[0]['branch_fields']);
    }
}
