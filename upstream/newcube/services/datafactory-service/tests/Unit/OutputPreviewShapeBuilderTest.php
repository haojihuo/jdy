<?php

namespace Tests\Unit;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Models\DfFlowNode;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\OutputPreviewShapeBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OutputPreviewShapeBuilderTest extends TestCase
{
    use RefreshDatabase;

    public function test_input_output_shape_keeps_null_zero_empty_and_duplicate_rows(): void
    {
        $this->seedSource('src_opsb_hr', [
            ['wo', 'Wo', 'string'],
            ['amt', 'Amt', 'decimal'],
            ['qty', 'Qty', 'integer'],
        ], [
            ['Wo' => 'A', 'Amt' => 12.5, 'Qty' => 0],
            ['Wo' => 'A', 'Amt' => 12.5, 'Qty' => 0],
            ['Wo' => 'B', 'Amt' => null, 'Qty' => null],
            ['Wo' => '', 'Amt' => -3.14, 'Qty' => ''],
        ]);
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'opsb_hr',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_opsb_hr', 'select_field_codes' => []],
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
        $shape = app(OutputPreviewShapeBuilder::class)->buildForOutputNode(1, (int) $saved['flow_id'], $outId, null);
        self::assertSame(['Wo', 'Amt', 'Qty'], $shape['columns']);
        self::assertCount(4, $shape['rows']);
        self::assertSame(0, $shape['rows'][0]['Qty']);
        self::assertNull($shape['rows'][2]['Amt']);
        self::assertSame('', $shape['rows'][3]['Wo']);
        self::assertFalse(in_array('not_a_column', $shape['columns'], true));
    }

    public function test_row_filter_then_output_reduces_rows(): void
    {
        $this->seedSource('src_opsb_rf', [
            ['wo', 'Wo', 'string'],
            ['qty', 'Qty', 'integer'],
        ], [
            ['Wo' => 'keep', 'Qty' => 0],
            ['Wo' => 'drop', 'Qty' => 1],
            ['Wo' => 'empty', 'Qty' => ''],
        ]);
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'opsb_rf',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_opsb_rf', 'select_field_codes' => []],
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
                            ['fieldCode' => 'Qty', 'operator' => '=', 'value' => 0],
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
                ['from_client_id' => 'in1', 'to_client_id' => 'rf1'],
                ['from_client_id' => 'rf1', 'to_client_id' => 'out1'],
            ],
        ]);
        $outId = (int) DfFlowNode::query()
            ->where('flow_id', $saved['flow_id'])
            ->where('node_type', 'output')
            ->value('id');
        $shape = app(OutputPreviewShapeBuilder::class)->buildForOutputNode(1, (int) $saved['flow_id'], $outId, null);
        self::assertCount(1, $shape['rows']);
        self::assertSame('keep', $shape['rows'][0]['Wo']);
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
