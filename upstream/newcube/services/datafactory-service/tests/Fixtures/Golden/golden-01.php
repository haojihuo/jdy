<?php

/**
 * DF-GOLDEN-01 CUBE 列身份（field_code）→ row_filter → field → output。
 *
 * 不连真实 CUBE HTTP：行数据本地种子，field_code === field_name，预览键与 cube_menu 规则一致。
 * 筛选 qty=10：0 与 null 不得误入（DF-001 MONTH 不在本流；本流验 0/null 边界）。
 */
return [
    'id' => 'DF-GOLDEN-01',
    'flow_name' => 'golden_01_cube_filter_clean',
    'df_map' => ['DF-001'],
    'sources' => [
        [
            'source_code' => 'src_g01_cube',
            'source_name' => 'golden01',
            'source_type' => 'file',
            'fields' => [
                ['field_code' => 'wo', 'field_name' => 'wo', 'field_type' => 'string'],
                ['field_code' => 'qty', 'field_name' => 'qty', 'field_type' => 'integer'],
                ['field_code' => 'amt', 'field_name' => 'amt', 'field_type' => 'decimal'],
                ['field_code' => 'memo', 'field_name' => 'memo', 'field_type' => 'string'],
            ],
            'rows' => [
                ['wo' => 'M001', 'qty' => 10, 'amt' => 1.5, 'memo' => 'keep-a'],
                ['wo' => 'M002', 'qty' => 0, 'amt' => 0, 'memo' => 'zero'],
                ['wo' => 'M003', 'qty' => null, 'amt' => null, 'memo' => 'null'],
                ['wo' => 'M004', 'qty' => 10, 'amt' => 1.5, 'memo' => 'keep-b'],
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
            'config' => ['dataset_code' => 'src_g01_cube', 'select_field_codes' => []],
        ],
        [
            'client_id' => 'rf1',
            'type' => 'row_filter',
            'name' => 'Rf',
            'pos_x' => 1,
            'pos_y' => 0,
            'config' => [
                'row_filter_logic' => 'AND',
                'row_filter_conditions' => [
                    ['fieldCode' => 'qty', 'fieldName' => 'qty', 'operator' => '=', 'value' => 10],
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
                ],
                'formula_fields' => [
                    ['name' => 'net', 'type' => 'integer', 'expression' => '[qty]'],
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
        ['from_client_id' => 'in1', 'to_client_id' => 'rf1'],
        ['from_client_id' => 'rf1', 'to_client_id' => 'cl1'],
        ['from_client_id' => 'cl1', 'to_client_id' => 'out1'],
    ],
    'expected' => [
        'columns' => ['wo', 'qty', 'net'],
        'row_count' => 2,
        'by_wo' => [
            'M001' => ['qty' => 10, 'net' => 10],
            'M004' => ['qty' => 10, 'net' => 10],
        ],
        'absent_wo' => ['M002', 'M003'],
        'qty_is_int' => true,
        'qty_mysql_prefix' => 'bigint',
    ],
];
