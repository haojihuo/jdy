<?php

/**
 * DF-GOLDEN-03 mysql sample_rows → row_filter → aggregate → output。
 *
 * 一行全值 + 一行全 NULL。筛选 int_col IS NOT NULL。
 * 聚合：varchar + date + datetime + SUM(decimal) + COUNT(int)。
 */
return [
    'id' => 'DF-GOLDEN-03',
    'flow_name' => 'golden_03_mysql_filter_agg',
    'df_map' => [],
    'sources' => [
        [
            'source_code' => 'src_g03_mysql',
            'source_name' => 'golden03',
            'source_type' => 'mysql',
            'fields' => [
                ['field_code' => 'int_col', 'field_name' => 'int_col', 'field_type' => 'integer'],
                ['field_code' => 'bigint_col', 'field_name' => 'bigint_col', 'field_type' => 'integer'],
                ['field_code' => 'decimal_col', 'field_name' => 'decimal_col', 'field_type' => 'decimal'],
                ['field_code' => 'varchar_col', 'field_name' => 'varchar_col', 'field_type' => 'string'],
                ['field_code' => 'date_col', 'field_name' => 'date_col', 'field_type' => 'date'],
                ['field_code' => 'datetime_col', 'field_name' => 'datetime_col', 'field_type' => 'datetime'],
            ],
            'rows' => [
                [
                    'int_col' => 7,
                    'bigint_col' => 9007199254740991,
                    'decimal_col' => 12.5,
                    'varchar_col' => 'keep',
                    'date_col' => '2026-03-15',
                    'datetime_col' => '2026-03-15 10:20:30',
                ],
                [
                    'int_col' => null,
                    'bigint_col' => null,
                    'decimal_col' => null,
                    'varchar_col' => null,
                    'date_col' => null,
                    'datetime_col' => null,
                ],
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
            'config' => ['dataset_code' => 'src_g03_mysql', 'select_field_codes' => []],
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
                    ['fieldCode' => 'int_col', 'fieldName' => 'int_col', 'operator' => 'IS NOT NULL', 'value' => null],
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
                    ['fieldCode' => 'varchar_col', 'fieldName' => 'varchar_col', 'fieldType' => 'string', 'sortOrder' => 0],
                    ['fieldCode' => 'date_col', 'fieldName' => 'date_col', 'fieldType' => 'date', 'sortOrder' => 1],
                    ['fieldCode' => 'datetime_col', 'fieldName' => 'datetime_col', 'fieldType' => 'datetime', 'sortOrder' => 2],
                ],
                'metrics' => [
                    [
                        'fieldCode' => 'decimal_col',
                        'fieldName' => 'decimal_col',
                        'fieldType' => 'decimal',
                        'aggregateFunc' => 'sum',
                        'aliasCode' => 'sum_decimal',
                        'aliasName' => 'sum_decimal',
                        'sortOrder' => 0,
                    ],
                    [
                        'fieldCode' => 'int_col',
                        'fieldName' => 'int_col',
                        'fieldType' => 'integer',
                        'aggregateFunc' => 'count',
                        'aliasCode' => 'count_int',
                        'aliasName' => 'count_int',
                        'sortOrder' => 1,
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
        ['from_client_id' => 'in1', 'to_client_id' => 'rf1'],
        ['from_client_id' => 'rf1', 'to_client_id' => 'agg1'],
        ['from_client_id' => 'agg1', 'to_client_id' => 'out1'],
    ],
    'expected' => [
        'row_count' => 1,
        'varchar_col' => 'keep',
        'date_col' => '2026-03-15',
        // ???? datetime ?? group_mode = ?-?-? ?:???????
        'datetime_col' => '2026-03-15 10:20',
        'sum_decimal' => 12.5,
        'count_int' => 1,
        'sum_is_numeric' => true,
        'date_mysql' => 'date',
        'datetime_mysql' => 'datetime',
    ],
];
