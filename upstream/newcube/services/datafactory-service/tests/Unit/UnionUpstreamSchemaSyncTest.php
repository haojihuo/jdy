<?php

namespace Tests\Unit;

use App\Models\DfFlowNode;
use App\Services\Flow\UnionResultBuilder;
use App\Services\Flow\UnionUpstreamSchemaSync;
use PHPUnit\Framework\TestCase;

class UnionUpstreamSchemaSyncTest extends TestCase
{
    public function test_resolve_maps_uses_saved_result_fields_not_upstream_column_union(): void
    {
        $sync = new UnionUpstreamSchemaSync;
        $branchShapes = [
            [
                'columns' => ['账户编码', '收款金额总额/元', '收款时间', '收款单号'],
                'rows' => [['账户编码' => 'A1', '收款单号' => 'R001', '收款金额总额/元' => 100]],
            ],
            [
                'columns' => ['账户编码', '付款金额总额/元', '付款单号'],
                'rows' => [['账户编码' => 'B1', '付款单号' => 'P001']],
            ],
        ];
        $unionConfig = [
            'result_fields' => [
                ['id' => 'rf1', 'key' => '账户编码'],
                ['id' => 'rf2', 'key' => '业务单据'],
                ['id' => 'rf3', 'key' => '收款金额'],
            ],
            'source_mappings' => [
                [
                    'branch_index' => 0,
                    'field_map' => [
                        '账户编码' => '账户编码',
                        '业务单据' => '收款单号',
                        '收款金额' => '收款金额总额/元',
                    ],
                ],
                [
                    'branch_index' => 1,
                    'field_map' => [
                        '账户编码' => '账户编码',
                        '业务单据' => '付款单号',
                        '收款金额' => '',
                    ],
                ],
            ],
        ];

        $maps = $sync->resolveNormMaps($branchShapes, $unionConfig, [new DfFlowNode, new DfFlowNode]);
        self::assertCount(3, $maps);
        self::assertSame(['账户编码', '业务单据', '收款金额'], array_column($maps, 'output_key'));
        self::assertSame('收款单号', $maps[1]['branch_fields'][0]);
        self::assertSame('付款单号', $maps[1]['branch_fields'][1]);

        $built = (new UnionResultBuilder)->build($branchShapes, $maps);
        self::assertSame(['账户编码', '业务单据', '收款金额'], $built['columns']);
        self::assertSame('A1', $built['rows'][0]['账户编码']);
        self::assertSame('R001', $built['rows'][0]['业务单据']);
    }

    public function test_resolve_maps_auto_aligns_when_no_result_fields(): void
    {
        $sync = new UnionUpstreamSchemaSync;
        $branchShapes = [
            ['columns' => ['账户编码', '金额'], 'rows' => [['账户编码' => 'A1', '金额' => 1]]],
            ['columns' => ['账户编码'], 'rows' => [['账户编码' => 'B1']]],
        ];
        $fieldNode = new DfFlowNode;
        $fieldNode->node_type = 'field';
        $fieldNode->config_json = [
            'selected_fields' => [
                [
                    'field_code' => 'pay_code',
                    'name' => '账户编码',
                    'source_column' => '付款账户编码',
                    'enabled' => true,
                    'type' => 'string',
                ],
            ],
        ];

        $maps = $sync->resolveNormMaps($branchShapes, [], [$fieldNode, new DfFlowNode]);
        self::assertNotEmpty($maps);
        self::assertContains('账户编码', array_column($maps, 'output_key'));
    }
}
