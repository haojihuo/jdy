<?php

/**
 * DF-GOLDEN-04 入库 / 出库 / 调整 UNION ALL → aggregate。
 *
 * 出库 qty 已写成 -10（符号取反后的消耗）。不使用 multi_join。
 * 边界：M009=0 进合计；M010=null 当前 SUM 无数值样本时结果为 0.0。
 */
return [
    'id' => 'DF-GOLDEN-04',
    'flow_name' => 'golden_04_union_consume',
    'df_map' => [],
    'sources' => [
        [
            'source_code' => 'src_g04_in',
            'source_name' => 'inbound',
            'source_type' => 'file',
            'fields' => [
                ['field_code' => 'wo', 'field_name' => 'wo', 'field_type' => 'string'],
                ['field_code' => 'qty', 'field_name' => 'qty', 'field_type' => 'decimal'],
            ],
            'rows' => [
                ['wo' => 'M001', 'qty' => 100],
                ['wo' => 'M002', 'qty' => 50],
                ['wo' => 'M009', 'qty' => 0],
                ['wo' => 'M010', 'qty' => null],
            ],
        ],
        [
            'source_code' => 'src_g04_out',
            'source_name' => 'outbound',
            'source_type' => 'file',
            'fields' => [
                ['field_code' => 'wo', 'field_name' => 'wo', 'field_type' => 'string'],
                ['field_code' => 'qty', 'field_name' => 'qty', 'field_type' => 'decimal'],
            ],
            'rows' => [
                ['wo' => 'M001', 'qty' => -10],
            ],
        ],
        [
            'source_code' => 'src_g04_adj',
            'source_name' => 'adjust',
            'source_type' => 'file',
            'fields' => [
                ['field_code' => 'wo', 'field_name' => 'wo', 'field_type' => 'string'],
                ['field_code' => 'qty', 'field_name' => 'qty', 'field_type' => 'decimal'],
            ],
            'rows' => [
                ['wo' => 'M001', 'qty' => 20],
                ['wo' => 'M002', 'qty' => 5],
            ],
        ],
    ],
    'nodes' => [
        [
            'client_id' => 'in_in',
            'type' => 'input',
            'name' => 'Inbound',
            'pos_x' => 0,
            'pos_y' => 0,
            'config' => ['dataset_code' => 'src_g04_in', 'select_field_codes' => []],
        ],
        [
            'client_id' => 'in_out',
            'type' => 'input',
            'name' => 'Outbound',
            'pos_x' => 0,
            'pos_y' => 1,
            'config' => ['dataset_code' => 'src_g04_out', 'select_field_codes' => []],
        ],
        [
            'client_id' => 'in_adj',
            'type' => 'input',
            'name' => 'Adjust',
            'pos_x' => 0,
            'pos_y' => 2,
            'config' => ['dataset_code' => 'src_g04_adj', 'select_field_codes' => []],
        ],
        [
            'client_id' => 'un1',
            'type' => 'union',
            'name' => 'Union',
            'pos_x' => 1,
            'pos_y' => 0,
            'config' => [
                'result_fields' => [
                    ['id' => '1', 'key' => 'wo'],
                    ['id' => '2', 'key' => 'qty'],
                ],
                'source_mappings' => [
                    ['branch_index' => 0, 'field_map' => ['wo' => 'wo', 'qty' => 'qty']],
                    ['branch_index' => 1, 'field_map' => ['wo' => 'wo', 'qty' => 'qty']],
                    ['branch_index' => 2, 'field_map' => ['wo' => 'wo', 'qty' => 'qty']],
                ],
            ],
        ],
        [
            'client_id' => 'agg1',
            'type' => 'aggregate',
            'name' => 'Agg',
            'pos_x' => 2,
            'pos_y' => 0,
            'config' => [
                'groupFields' => [
                    ['fieldCode' => 'wo', 'fieldName' => 'wo', 'fieldType' => 'string', 'sortOrder' => 0],
                ],
                'metrics' => [
                    [
                        'fieldCode' => 'qty',
                        'fieldName' => 'qty',
                        'fieldType' => 'decimal',
                        'aggregateFunc' => 'sum',
                        'aliasCode' => 'sum_qty',
                        'aliasName' => 'sum_qty',
                        'sortOrder' => 0,
                    ],
                ],
            ],
        ],
        [
            'client_id' => 'out1',
            'type' => 'output',
            'name' => 'Out',
            'pos_x' => 3,
            'pos_y' => 0,
            'config' => ['output_visible_fields' => []],
        ],
    ],
    'edges' => [
        ['from_client_id' => 'in_in', 'to_client_id' => 'un1'],
        ['from_client_id' => 'in_out', 'to_client_id' => 'un1'],
        ['from_client_id' => 'in_adj', 'to_client_id' => 'un1'],
        ['from_client_id' => 'un1', 'to_client_id' => 'agg1'],
        ['from_client_id' => 'agg1', 'to_client_id' => 'out1'],
    ],
    'expected' => [
        'by_wo' => [
            'M001' => 110.0,
            'M002' => 55.0,
            'M009' => 0.0,
            'M010' => 0.0,
        ],
        'notes' => 'M001=100-10+20=110；M002=50+5=55。M010 仅 null，当前 SUM 返回 0.0。',
    ],
];
