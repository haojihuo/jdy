<?php

namespace Tests\Unit;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Models\DfFlowNode;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\OutputColumnTypeResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OutputColumnTypeResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_column_setting_decimal_propagates_to_output_mysql_type(): void
    {
        $this->seedSource('src_oct_clean', [
            ['amt', 'Amt', 'string'],
        ], [['Amt' => '12.50']]);
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'oct_clean',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_oct_clean', 'select_field_codes' => []],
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
        ]);
        $outId = (int) DfFlowNode::query()
            ->where('flow_id', $saved['flow_id'])
            ->where('node_type', 'output')
            ->value('id');
        $cols = app(OutputColumnTypeResolver::class)->resolveForOutputNode(1, (int) $saved['flow_id'], $outId, null);
        self::assertNotEmpty($cols);
        $amt = collect($cols)->first(fn ($c) => ($c['label'] ?? '') === 'Amt' || ($c['field'] ?? '') === 'Amt');
        self::assertIsArray($amt);
        self::assertTrue(str_starts_with((string) $amt['mysql_type'], 'decimal(18,4)'));
    }

    public function test_input_date_datetime_json_integer_map_to_mysql(): void
    {
        $this->seedSource('src_oct_types', [
            ['happen_at', 'HappenAt', 'date'],
            ['happen_ts', 'HappenTs', 'datetime'],
            ['extra', 'Extra', 'json'],
            ['qty', 'Qty', 'integer'],
        ], [[
            'HappenAt' => '2026-01-02',
            'HappenTs' => '2026-01-02 15:04:05',
            'Extra' => '{"k":1}',
            'Qty' => 0,
        ]]);
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'oct_types',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_oct_types', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => ['output_visible_fields' => []],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'out1'],
            ],
        ]);
        $outId = (int) DfFlowNode::query()
            ->where('flow_id', $saved['flow_id'])
            ->where('node_type', 'output')
            ->value('id');
        $cols = app(OutputColumnTypeResolver::class)->resolveForOutputNode(1, (int) $saved['flow_id'], $outId, null);
        $byField = [];
        foreach ($cols as $c) {
            $byField[(string) $c['field']] = $c;
        }
        self::assertSame('date', $byField['HappenAt']['mysql_type'] ?? null);
        self::assertSame('datetime', $byField['HappenTs']['mysql_type'] ?? null);
        self::assertSame('json', $byField['Extra']['mysql_type'] ?? null);
        self::assertSame('bigint', $byField['Qty']['mysql_type'] ?? null);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $fields
     * @param  list<array<string, mixed>>  $rows
     */
    private function seedSource(string $code, array $fields, array $rows): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => $code,
            'source_name' => $code,
            'source_type' => 'file',
            'source_category' => 'import',
            'connection_type' => 'push',
            'config_json' => [],
            'status' => 1,
        ]);
        $obj = DfDataSourceObject::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'object_code' => 'sheet1',
            'object_name' => 'Sheet1',
            'object_type' => 'file_sheet',
            'origin_name' => 's1',
            'schema_name' => null,
            'primary_key_json' => null,
            'extra_json' => null,
            'status' => 1,
        ]);
        foreach ($fields as $i => [$fcode, $fname, $ftype]) {
            DfDataSourceField::query()->create([
                'tenant_id' => null,
                'app_id' => 1,
                'data_source_id' => $ds->id,
                'object_id' => $obj->id,
                'field_code' => $fcode,
                'field_name' => $fname,
                'field_type' => $ftype,
                'is_nullable' => 1,
                'is_primary_key' => 0,
                'is_partition_key' => 0,
                'sort_no' => $i,
                'status' => 1,
            ]);
        }
        $job = DfFileImportJob::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'job_no' => 'job_'.$code.'_'.bin2hex(random_bytes(4)),
            'import_type' => 'csv',
            'file_name' => 't.csv',
            'file_ext' => 'csv',
            'mime_type' => 'text/csv',
            'file_size' => 1,
            'storage_disk' => 'local',
            'storage_path' => '/dev/null',
            'parse_status' => 'success',
            'parsed_rows' => count($rows),
            'sample_rows_json' => $rows,
            'parsed_at' => now(),
        ]);
        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }
}
