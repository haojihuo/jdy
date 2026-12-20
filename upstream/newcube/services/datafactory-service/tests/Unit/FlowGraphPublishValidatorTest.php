<?php

namespace Tests\Unit;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\FlowGraphPublishValidator;
use App\Services\Flow\FlowPublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class FlowGraphPublishValidatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_two_outputs_are_rejected(): void
    {
        $this->seedMinimalSource();
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'two_out',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_val_test', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out1',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => ['output_visible_fields' => []],
                ],
                [
                    'client_id' => 'out2',
                    'type' => 'output',
                    'name' => 'Out2',
                    'pos_x' => 1,
                    'pos_y' => 1,
                    'config' => ['output_visible_fields' => []],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'out1'],
                ['from_client_id' => 'in1', 'to_client_id' => 'out2'],
            ],
        ]);
        $this->assertPublishFails((int) $saved['flow_id']);
    }

    public function test_join_without_conditions_is_rejected(): void
    {
        $this->seedMinimalSource();
        $this->seedMinimalSource('src_val_test_b');
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'join_no_cond',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'L',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_val_test', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'in2',
                    'type' => 'input',
                    'name' => 'R',
                    'pos_x' => 0,
                    'pos_y' => 1,
                    'config' => ['dataset_code' => 'src_val_test_b', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'j1',
                    'type' => 'join',
                    'name' => 'Join',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'join_type' => 'left',
                        'join_conditions' => [],
                        'join_visible_fields' => [],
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
                ['from_client_id' => 'in1', 'to_client_id' => 'j1'],
                ['from_client_id' => 'in2', 'to_client_id' => 'j1'],
                ['from_client_id' => 'j1', 'to_client_id' => 'out1'],
            ],
        ]);
        $this->assertPublishFails((int) $saved['flow_id']);
    }

    public function test_union_with_one_inbound_is_rejected(): void
    {
        $this->seedMinimalSource();
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'union_one',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_val_test', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'u1',
                    'type' => 'union',
                    'name' => 'Union',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'result_fields' => [['key' => 'Col A']],
                        'source_mappings' => [
                            ['branch_index' => 0, 'field_map' => ['Col A' => 'Col A']],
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
                ['from_client_id' => 'in1', 'to_client_id' => 'u1'],
                ['from_client_id' => 'u1', 'to_client_id' => 'out1'],
            ],
        ]);
        $this->assertPublishFails((int) $saved['flow_id']);
    }

    public function test_row_filter_missing_field_is_rejected(): void
    {
        $this->seedMinimalSource();
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'rf_missing',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_val_test', 'select_field_codes' => []],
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
                            ['fieldCode' => 'not_a_column', 'operator' => '=', 'value' => 'x'],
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
        $this->assertPublishFails((int) $saved['flow_id']);
    }

    public function test_linear_input_output_passes_validator(): void
    {
        $this->seedMinimalSource();
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'ok_line',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_val_test', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => ['output_visible_fields' => [], 'target_table_name' => 'df_rt_val_ok'],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'out1'],
            ],
        ]);
        app(FlowGraphPublishValidator::class)->validate(1, (int) $saved['flow_id']);
        self::assertTrue(true);
    }

    private function assertPublishFails(int $flowId): void
    {
        try {
            app(FlowPublishService::class)->publish(1, $flowId);
            self::fail('expected ValidationException');
        } catch (ValidationException $e) {
            $msgs = $e->errors()['publish'] ?? $e->errors();
            self::assertNotEmpty($msgs);
        }
    }

    private function seedMinimalSource(string $code = 'src_val_test'): void
    {
        if (DfDataSource::query()->where('source_code', $code)->exists()) {
            return;
        }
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
            'object_code' => 'o1',
            'object_name' => 'o1',
            'object_type' => 'file_sheet',
            'origin_name' => 'o1',
            'schema_name' => null,
            'primary_key_json' => null,
            'extra_json' => null,
            'status' => 1,
        ]);
        DfDataSourceField::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'object_id' => $obj->id,
            'field_code' => 'col_a',
            'field_name' => 'Col A',
            'field_type' => 'string',
            'is_nullable' => 1,
            'is_primary_key' => 0,
            'is_partition_key' => 0,
            'sort_no' => 1,
            'status' => 1,
        ]);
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
            'sample_rows_json' => [['Col A' => 'x']],
            'parsed_at' => now(),
        ]);
        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }
}
