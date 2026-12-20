<?php

namespace Tests\Unit\Golden;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\Fixtures\Golden\GoldenFlowSeed;
use Tests\TestCase;

#[Group('golden')]
class FieldSchemaPropagateGoldenTest extends TestCase
{
    use RefreshDatabase;

    public function test_field_node_decimal_and_integer_propagate_to_output_mysql(): void
    {
        $fixture = [
            'flow_name' => 'golden_field_schema_propagate',
            'sources' => [
                [
                    'source_code' => 'src_g_schema',
                    'source_name' => 'schema',
                    'source_type' => 'file',
                    'fields' => [
                        ['field_code' => 'amt', 'field_name' => 'Amt', 'field_type' => 'string'],
                        ['field_code' => 'qty', 'field_name' => 'Qty', 'field_type' => 'string'],
                    ],
                    'rows' => [
                        ['Amt' => '12.50', 'Qty' => '10'],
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
                    'config' => ['dataset_code' => 'src_g_schema', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'cl1',
                    'type' => 'field',
                    'name' => 'Cols',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'selected_fields' => [
                            [
                                'field_code' => 'amt',
                                'name' => 'Amt',
                                'type' => 'decimal',
                                'enabled' => true,
                                'source_column' => 'Amt',
                            ],
                            [
                                'field_code' => 'qty',
                                'name' => 'Qty',
                                'type' => 'integer',
                                'enabled' => true,
                                'source_column' => 'Qty',
                            ],
                        ],
                    ],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 2,
                    'pos_y' => 0,
                    'config' => ['output_visible_fields' => []],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'cl1'],
                ['from_client_id' => 'cl1', 'to_client_id' => 'out1'],
            ],
        ];

        $run = GoldenFlowSeed::saveAndShape($fixture);
        $byField = [];
        foreach ($run['types'] as $c) {
            $byField[(string) ($c['field'] ?? '')] = $c;
        }
        self::assertTrue(str_starts_with((string) ($byField['Amt']['mysql_type'] ?? ''), 'decimal(18,4)'));
        self::assertSame('bigint', $byField['Qty']['mysql_type'] ?? null);
        self::assertIsFloat($run['shape']['rows'][0]['Amt'] ?? null);
        self::assertIsInt($run['shape']['rows'][0]['Qty'] ?? null);
    }
}
