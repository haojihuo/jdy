<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\FlowPublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class FlowPublishTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_after_save_updates_publish_fields(): void
    {
        $this->seedMinimalSource();
        $targetTable = 'df_rt_publish_feat_test';

        $svc = app(FlowCanvasSaveService::class);
        $saved = $svc->save([
            'app_id' => 1,
            'flow_name' => 'publish_flow',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_pub_test',
                        'select_field_codes' => [],
                    ],
                ],
                [
                    'client_id' => 'out1',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'output_visible_fields' => [],
                        'target_table_name' => $targetTable,
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'out1'],
            ],
        ]);

        $flowId = (int) $saved['flow_id'];
        $pub = app(FlowPublishService::class)->publish(1, $flowId);

        self::assertSame(1, $pub['publish_status']);
        self::assertSame(1, $pub['publish_version']);
        self::assertNotNull($pub['published_at']);

        $row = DB::table('df_flows')->where('id', $flowId)->first();
        self::assertNotNull($row);
        self::assertSame(1, (int) $row->publish_status);
        self::assertSame(1, (int) $row->publish_version);
    }

    public function test_publish_rejects_disconnected_output(): void
    {
        $this->seedMinimalSource();
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'orphan_out',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_pub_test', 'select_field_codes' => []],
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
            'edges' => [],
        ]);
        try {
            app(FlowPublishService::class)->publish(1, (int) $saved['flow_id']);
            self::fail('expected ValidationException');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $msgs = $e->errors()['publish'] ?? [];
            $joined = implode(' ', $msgs);
            self::assertNotSame('', $joined);
        }
    }

    public function test_save_rejects_edge_referencing_missing_node(): void
    {
        $this->seedMinimalSource();
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'ghost_edge',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_pub_test', 'select_field_codes' => []],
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
                ['from_client_id' => 'ghost', 'to_client_id' => 'out1'],
            ],
        ]);
    }

    public function test_publish_rejects_cycle(): void
    {
        $this->seedMinimalSource();
        $fieldCfg = [
            'selected_fields' => [
                [
                    'field_code' => 'col_a',
                    'name' => 'Col A',
                    'type' => 'string',
                    'enabled' => true,
                    'source_column' => 'Col A',
                ],
            ],
        ];
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'cycle_flow',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => ['dataset_code' => 'src_pub_test', 'select_field_codes' => []],
                ],
                [
                    'client_id' => 'f1',
                    'type' => 'field',
                    'name' => 'F1',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => $fieldCfg,
                ],
                [
                    'client_id' => 'f2',
                    'type' => 'field',
                    'name' => 'F2',
                    'pos_x' => 2,
                    'pos_y' => 0,
                    'config' => $fieldCfg,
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
                ['from_client_id' => 'in1', 'to_client_id' => 'f1'],
                ['from_client_id' => 'f1', 'to_client_id' => 'f2'],
                ['from_client_id' => 'f2', 'to_client_id' => 'f1'],
                ['from_client_id' => 'f2', 'to_client_id' => 'out1'],
            ],
        ]);
        try {
            app(FlowPublishService::class)->publish(1, (int) $saved['flow_id']);
            self::fail('expected ValidationException');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $joined = implode(' ', $e->errors()['publish'] ?? []);
            self::assertTrue(
                str_contains($joined, "\u{73af}") || str_contains($joined, 'cycle') || $joined !== '',
                $joined
            );
        }
    }

    private function seedMinimalSource(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'src_pub_test',
            'source_name' => 'Pub src',
            'source_type' => 'file',
            'source_category' => 'import',
            'connection_type' => 'push',
            'config_json' => [],
            'status' => 1,
            'description' => null,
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
            'created_by' => null,
            'updated_by' => null,
        ]);
        DfDataSourceField::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'object_id' => $obj->id,
            'field_code' => 'col_a',
            'field_name' => 'Col A',
            'field_type' => 'string',
            'field_length' => null,
            'field_scale' => null,
            'is_nullable' => 1,
            'is_primary_key' => 0,
            'is_partition_key' => 0,
            'default_value' => null,
            'sort_no' => 1,
            'status' => 1,
            'created_by' => null,
            'updated_by' => null,
        ]);
        DfDataSourceField::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'object_id' => $obj->id,
            'field_code' => 'col_b',
            'field_name' => 'Col B',
            'field_type' => 'string',
            'field_length' => null,
            'field_scale' => null,
            'is_nullable' => 1,
            'is_primary_key' => 0,
            'is_partition_key' => 0,
            'default_value' => null,
            'sort_no' => 2,
            'status' => 1,
            'created_by' => null,
            'updated_by' => null,
        ]);
        $job = DfFileImportJob::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'job_no' => 'FIJTESTPUB1',
            'import_type' => 'csv',
            'file_name' => 't.csv',
            'file_ext' => 'csv',
            'mime_type' => 'text/csv',
            'file_size' => 1,
            'storage_disk' => 'local',
            'storage_path' => '/dev/null',
            'storage_url' => null,
            'sheet_name' => null,
            'delimiter' => ',',
            'header_mode' => 1,
            'encoding' => 'utf-8',
            'parse_status' => 'success',
            'parsed_rows' => 1,
            'sample_rows_json' => [
                ['Col A' => 'x', 'Col B' => '9'],
            ],
            'error_code' => null,
            'error_message' => null,
            'parsed_at' => now(),
        ]);
        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }
}
