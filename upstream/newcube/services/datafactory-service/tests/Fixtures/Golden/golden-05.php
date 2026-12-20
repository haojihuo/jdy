<?php

/**
 * DF-GOLDEN-05 三路 multi_join → field → output。
 *
 * 策略 full_dimension（当前默认）。缺失度量按 MultiJoinResultBuilder 填 0（非 null）。
 * 先按表聚合再拼接，M001 的 B 重复行不把 C.flag 再乘一遍。
 * 映射：笛卡尔膨胀 → DF-003（本流用 full_dimension 规避）。
 */
return [
    'id' => 'DF-GOLDEN-05',
    'flow_name' => 'golden_05_multi_join',
    'df_map' => ['DF-003'],
    'sources' => [
        [
            'source_code' => 'src_g05_a',
            'source_name' => 'dim',
            'source_type' => 'file',
            'fields' => [
                ['field_code' => 'wo', 'field_name' => 'wo', 'field_type' => 'string'],
                ['field_code' => 'name', 'field_name' => 'name', 'field_type' => 'string'],
            ],
            'rows' => [
                ['wo' => 'M001', 'name' => 'jia'],
                ['wo' => 'M002', 'name' => 'yi'],
                ['wo' => 'M003', 'name' => 'bing'],
            ],
        ],
        [
            'source_code' => 'src_g05_b',
            'source_name' => 'qty',
            'source_type' => 'file',
            'fields' => [
                ['field_code' => 'wo', 'field_name' => 'wo', 'field_type' => 'string'],
                ['field_code' => 'qty', 'field_name' => 'qty', 'field_type' => 'integer'],
            ],
            'rows' => [
                ['wo' => 'M001', 'qty' => 2],
                ['wo' => 'M001', 'qty' => 2],
                ['wo' => 'M002', 'qty' => null],
            ],
        ],
        [
            'source_code' => 'src_g05_c',
            'source_name' => 'flag',
            'source_type' => 'file',
            'fields' => [
                ['field_code' => 'wo', 'field_name' => 'wo', 'field_type' => 'string'],
                ['field_code' => 'flag', 'field_name' => 'flag', 'field_type' => 'integer'],
            ],
            'rows' => [
                ['wo' => 'M001', 'flag' => 1],
                ['wo' => 'M004', 'flag' => 9],
            ],
        ],
    ],
    'nodes' => [
        [
            'client_id' => 'in_a',
            'type' => 'input',
            'name' => 'A',
            'pos_x' => 0,
            'pos_y' => 0,
            'config' => ['dataset_code' => 'src_g05_a', 'select_field_codes' => []],
        ],
        [
            'client_id' => 'in_b',
            'type' => 'input',
            'name' => 'B',
            'pos_x' => 0,
            'pos_y' => 1,
            'config' => ['dataset_code' => 'src_g05_b', 'select_field_codes' => []],
        ],
        [
            'client_id' => 'in_c',
            'type' => 'input',
            'name' => 'C',
            'pos_x' => 0,
            'pos_y' => 2,
            'config' => ['dataset_code' => 'src_g05_c', 'select_field_codes' => []],
        ],
        [
            'client_id' => 'mj1',
            'type' => 'multi_join',
            'name' => 'MJ',
            'pos_x' => 1,
            'pos_y' => 0,
            'config' => [
                'join_strategy' => 'full_dimension',
                'dimensions' => [
                    [
                        'dimension_code' => 'wo',
                        'dimension_name' => 'wo',
                        'fields' => ['wo', 'wo', 'wo'],
                    ],
                ],
                'measures' => [
                    [
                        'branch_index' => 1,
                        'field' => 'qty',
                        'aggregate' => 'sum',
                        'output_field' => 'qty',
                    ],
                    [
                        'branch_index' => 2,
                        'field' => 'flag',
                        'aggregate' => 'max',
                        'output_field' => 'flag',
                    ],
                ],
            ],
        ],
        [
            'client_id' => 'cl1',
            'type' => 'field',
            'name' => 'Cols',
            'pos_x' => 2,
            'pos_y' => 0,
            'config' => [
                'selected_fields' => [
                    [
                        'field_code' => 'wo',
                        'name' => 'wo',
                        'type' => 'string',
                        'enabled' => true,
                        'source_column' => 'wo',
                    ],
                    [
                        'field_code' => 'qty',
                        'name' => 'qty',
                        'type' => 'integer',
                        'enabled' => true,
                        'source_column' => 'qty',
                    ],
                    [
                        'field_code' => 'flag',
                        'name' => 'flag',
                        'type' => 'integer',
                        'enabled' => true,
                        'source_column' => 'flag',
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
        ['from_client_id' => 'in_a', 'to_client_id' => 'mj1'],
        ['from_client_id' => 'in_b', 'to_client_id' => 'mj1'],
        ['from_client_id' => 'in_c', 'to_client_id' => 'mj1'],
        ['from_client_id' => 'mj1', 'to_client_id' => 'cl1'],
        ['from_client_id' => 'cl1', 'to_client_id' => 'out1'],
    ],
    'expected' => [
        'columns' => ['wo', 'qty', 'flag'],
        'row_count' => 4,
        'by_wo' => [
            'M001' => ['qty' => 4, 'flag' => 1],
            'M002' => ['qty' => 0, 'flag' => 0],
            'M003' => ['qty' => 0, 'flag' => 0],
            'M004' => ['qty' => 0, 'flag' => 9],
        ],
        'notes' => 'M002 源 qty=null，SUM 后为 0；缺表度量填 0。M004 仅 C 侧，full_dimension 保留。',
    ],
];
