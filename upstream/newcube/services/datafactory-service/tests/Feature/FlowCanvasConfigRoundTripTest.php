<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Models\DfNodeInputConfig;
use App\Models\DfNodeJoinConfig;
use App\Services\Flow\FlowCanvasLoadService;
use App\Services\Flow\FlowCanvasSaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FlowCanvasConfigRoundTripTest extends TestCase
{
    use RefreshDatabase;

    public function test_camel_case_select_fields_round_trip_and_empty_means_all(): void
    {
        $this->seedSource('src_rt_in', [['col_a', 'Col A', 'string'], ['col_b', 'Col B', 'string']]);
        $svc = app(FlowCanvasSaveService::class);
        $saved = $svc->save([
            'app_id' => 1,
            'flow_name' => 'rt_camel',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 12.5,
                    'pos_y' => 8,
                    'config' => [
                        'datasetCode' => 'src_rt_in',
                        'selectFieldCodes' => ['col_a'],
                    ],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 40,
                    'pos_y' => 8,
                    'config' => [
                        'outputVisibleFields' => [],
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'out1'],
            ],
        ]);
        $loaded = app(FlowCanvasLoadService::class)->loadForEdit(1, (int) $saved['flow_id']);
        $in = collect($loaded['nodes'])->firstWhere('type', 'input');
        self::assertSame(['col_a'], $in['config']['select_field_codes'] ?? null);
        self::assertSame(12.5, (float) $in['pos_x']);
        self::assertCount(1, $loaded['edges']);

        $empty = $svc->save([
            'app_id' => 1,
            'flow_id' => (int) $saved['flow_id'],
            'flow_name' => 'rt_camel',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 12.5,
                    'pos_y' => 8,
                    'config' => [
                        'dataset_code' => 'src_rt_in',
                        'select_field_codes' => [],
                    ],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 40,
                    'pos_y' => 8,
                    'config' => ['output_visible_fields' => []],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'out1'],
            ],
        ]);
        $dbIn = DfNodeInputConfig::query()->where('flow_id', $empty['flow_id'])->first();
        self::assertNotNull($dbIn);
        self::assertNull($dbIn->select_fields_json);
        $reloaded = app(FlowCanvasLoadService::class)->loadForEdit(1, (int) $empty['flow_id']);
        $in2 = collect($reloaded['nodes'])->firstWhere('type', 'input');
        self::assertArrayNotHasKey('select_field_codes', $in2['config'] ?? []);
    }

    public function test_join_empty_visible_stores_null_and_row_filter_config_echoes(): void
    {
        $this->seedSource('src_rt_l', [['k', 'K', 'string']]);
        $this->seedSource('src_rt_r', [['k', 'K', 'string'], ['n', 'N', 'string']]);
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'rt_join',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'L',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_rt_l', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'in2',
                    'type' => 'input',
                    'name' => 'R',
                    'pos_x' => 0,
                    'pos_y' => 1,
                    'config' => ['dataset_code' => 'src_rt_r', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'j1',
                    'type' => 'join',
                    'name' => 'Join',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'join_type' => 'left',
                        'join_conditions' => [['leftField' => 'K', 'rightField' => 'K']],
                        'join_visible_fields' => [],
                    ],
                ],
                [
                    'client_id' => 'rf1',
                    'type' => 'row_filter',
                    'name' => 'Rf',
                    'pos_x' => 2,
                    'pos_y' => 0,
                    'config' => [
                        'row_filter_logic' => 'AND',
                        'row_filter_conditions' => [
                            ['fieldCode' => 'K', 'operator' => 'IS NOT NULL', 'value' => null],
                        ],
                    ],
                ],
                [
                    'client_id' => 'd1',
                    'type' => 'dedupe',
                    'name' => 'D',
                    'pos_x' => 3,
                    'pos_y' => 0,
                    'config' => [
                        'dedupe_fields' => [['fieldCode' => 'K']],
                    ],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 4,
                    'pos_y' => 0,
                    'config' => ['output_visible_fields' => []],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'j1'],
                ['from_client_id' => 'in2', 'to_client_id' => 'j1'],
                ['from_client_id' => 'j1', 'to_client_id' => 'rf1'],
                ['from_client_id' => 'rf1', 'to_client_id' => 'd1'],
                ['from_client_id' => 'd1', 'to_client_id' => 'out1'],
            ],
        ]);
        $join = DfNodeJoinConfig::query()->where('flow_id', $saved['flow_id'])->first();
        self::assertNotNull($join);
        self::assertNull($join->select_fields_json);

        $loaded = app(FlowCanvasLoadService::class)->loadForEdit(1, (int) $saved['flow_id']);
        $joinNode = collect($loaded['nodes'])->firstWhere('type', 'join');
        self::assertArrayNotHasKey('join_visible_fields', $joinNode['config'] ?? []);
        self::assertSame('left', $joinNode['config']['join_type'] ?? null);
        self::assertNotEmpty($joinNode['config']['join_conditions'] ?? []);

        $rf = collect($loaded['nodes'])->firstWhere('type', 'row_filter');
        self::assertSame('AND', $rf['config']['row_filter_logic'] ?? null);
        self::assertSame('K', $rf['config']['row_filter_conditions'][0]['fieldCode'] ?? null);

        $dd = collect($loaded['nodes'])->firstWhere('type', 'dedupe');
        self::assertSame('K', $dd['config']['dedupe_fields'][0]['fieldCode'] ?? null);
        self::assertCount(5, $loaded['edges']);
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string}>  $fields
     */
    private function seedSource(string $code, array $fields): void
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
        $sample = [];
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
            $sample[$fname] = 'v';
        }
        $job = DfFileImportJob::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'job_no' => 'job_'.$code,
            'import_type' => 'csv',
            'file_name' => 't.csv',
            'file_ext' => 'csv',
            'mime_type' => 'text/csv',
            'file_size' => 1,
            'storage_disk' => 'local',
            'storage_path' => '/dev/null',
            'parse_status' => 'success',
            'parsed_rows' => 1,
            'sample_rows_json' => [$sample],
            'parsed_at' => now(),
        ]);
        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }
}
