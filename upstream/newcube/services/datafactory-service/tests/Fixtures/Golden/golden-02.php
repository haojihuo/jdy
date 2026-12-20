<?php

use Tests\Fixtures\Golden\HighRiskCells;

/**
 * DF-GOLDEN-02 文件 → dedupe → aggregate → output。
 *
 * Expected 按当前产品 DF-002：null≡''，0≡'0'，0≢''。
 * 不去改去重逻辑。null/空不进 SUM，0 进 SUM。
 */
return [
    'id' => 'DF-GOLDEN-02',
    'flow_name' => 'golden_02_file_dedupe_agg',
    'df_map' => ['DF-002'],
    'sources' => [
        [
            'source_code' => 'src_g02_file',
            'source_name' => 'golden02',
            'source_type' => 'file',
            'fields' => [
                ['field_code' => 'wo', 'field_name' => 'wo', 'field_type' => 'string'],
                ['field_code' => 'qty', 'field_name' => 'qty', 'field_type' => 'integer'],
            ],
            'rows' => [
                ['wo' => 'M001', 'qty' => 100],
                ['wo' => 'M001', 'qty' => 100],
                ['wo' => 'M002', 'qty' => 50],
                ['wo' => 'M002', 'qty' => HighRiskCells::NIL],
                ['wo' => 'M003', 'qty' => HighRiskCells::EMPTY],
                ['wo' => 'M003', 'qty' => HighRiskCells::ZERO_INT],
            ],
        ],
    ],
    'nodes' => [
        [
            'client_id' => 'in1',
            'type' => 'input',
            'name' => 'In',
            'pos_x' => 0,
            'pos_y' => 0,
            'config' => ['dataset_code' => 'src_g02_file', 'select_field_codes' => []],
        ],
        [
            'client_id' => 'd1',
            'type' => 'dedupe',
            'name' => 'Dedupe',
            'pos_x' => 1,
            'pos_y' => 0,
            'config' => [
                'dedupe_fields' => [
                    ['fieldCode' => 'wo', 'fieldName' => 'wo'],
                    ['fieldCode' => 'qty', 'fieldName' => 'qty'],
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
                        'fieldType' => 'integer',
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
        ['from_client_id' => 'in1', 'to_client_id' => 'd1'],
        ['from_client_id' => 'd1', 'to_client_id' => 'agg1'],
        ['from_client_id' => 'agg1', 'to_client_id' => 'out1'],
    ],
    'expected' => [
        'columns' => ['wo', 'sum_qty'],
        'row_count' => 3,
        'by_wo' => [
            'M001' => 100.0,
            'M002' => 50.0,
            'M003' => 0.0,
        ],
        'notes' => 'M003: 空串与 0 不去重合并（0≢\'\'），SUM 只计 0。M002: null 不进 SUM。',
    ],
];
