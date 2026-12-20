<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Models\DfFlowNode;
use App\Models\DfNodeAggregateConfig;
use App\Services\Flow\FlowCanvasSaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FlowSaveAggregateNodeTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'df_rt_feature_agg_test';

    public function test_save_unconfigured_aggregate_persists_empty_json_arrays(): void
    {
        $result = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'agg_empty_draft',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'agg1',
                    'type' => 'aggregate',
                    'name' => 'Agg',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'groupFields' => [],
                        'metrics' => [],
                    ],
                ],
            ],
            'edges' => [],
        ]);

        $node = DfFlowNode::query()
            ->where('flow_id', $result['flow_id'])
            ->where('node_type', 'aggregate')
            ->first();
        self::assertNotNull($node);
        $cfg = DfNodeAggregateConfig::query()->where('node_id', $node->id)->first();
        self::assertNotNull($cfg);
        self::assertSame([], $cfg->group_fields_json);
        self::assertSame([], $cfg->aggregate_fields_json);
    }

    public function test_save_then_materialize_input_aggregate_output_grouped_sums(): void
    {
        $this->seedTwoRowFileDataSource();
        $targetTable = self::TABLE;

        $svc = app(FlowCanvasSaveService::class);
        $result = $svc->save([
            'app_id' => 1,
            'flow_name' => 'agg_flow',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_agg_test',
                        'select_field_codes' => [],
                    ],
                ],
                [
                    'client_id' => 'agg1',
                    'type' => 'aggregate',
                    'name' => 'Agg',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'groupFields' => [
                            ['fieldCode' => 'col_a', 'fieldName' => 'Col A', 'fieldType' => 'string', 'sortOrder' => 0],
                        ],
                        'metrics' => [
                            [
                                'fieldCode' => 'col_b',
                                'fieldName' => 'Col B',
                                'fieldType' => 'decimal',
                                'aggregateFunc' => 'sum',
                                'aliasCode' => 'sum_b',
                                'aliasName' => '合计B',
                                'sortOrder' => 0,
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
                    'config' => [
                        'output_visible_fields' => [],
                        'target_table_name' => $targetTable,
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'agg1'],
                ['from_client_id' => 'agg1', 'to_client_id' => 'out1'],
            ],
        ]);

        self::assertArrayHasKey('flow_id', $result);
        self::assertTrue(Schema::hasTable($targetTable));

        app(\App\Services\Flow\FlowOutputMaterializeService::class)->materialize(1, (int) $result['flow_id']);

        $rows = DB::table($targetTable)->orderBy('id')->get();
        self::assertCount(1, $rows);
        $decoded = json_decode((string) $rows[0]->df_row, true);
        self::assertIsArray($decoded);
        self::assertSame('g1', $decoded['Col A'] ?? null);
        self::assertEqualsWithDelta(300.0, (float) ($decoded['合计B'] ?? 0), 0.0001);
    }

    public function test_input_row_filter_aggregate_output_matches_filtered_sum(): void
    {
        $this->seedFilterAggSource();
        $targetTable = 'df_rt_feature_rf_agg_test';
        $result = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'rf_agg',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_rf_agg_test',
                        'select_field_codes' => [],
                    ],
                ],
                [
                    'client_id' => 'rf1',
                    'type' => 'row_filter',
                    'name' => 'Filter',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'row_filter_logic' => 'AND',
                        'row_filter_conditions' => [
                            ['fieldCode' => 'Col A', 'fieldName' => 'Col A', 'operator' => '=', 'value' => 'g1'],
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
                            ['fieldCode' => 'col_a', 'fieldName' => 'Col A', 'fieldType' => 'string', 'sortOrder' => 0],
                        ],
                        'metrics' => [
                            [
                                'fieldCode' => 'col_b',
                                'fieldName' => 'Col B',
                                'fieldType' => 'decimal',
                                'aggregateFunc' => 'sum',
                                'aliasCode' => 'sum_b',
                                'aliasName' => "\u{5408}\u{8ba1}B",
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
                    'config' => [
                        'output_visible_fields' => [],
                        'target_table_name' => $targetTable,
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'rf1'],
                ['from_client_id' => 'rf1', 'to_client_id' => 'agg1'],
                ['from_client_id' => 'agg1', 'to_client_id' => 'out1'],
            ],
        ]);

        app(\App\Services\Flow\FlowOutputMaterializeService::class)->materialize(1, (int) $result['flow_id']);
        $rows = DB::table($targetTable)->orderBy('id')->get();
        self::assertCount(1, $rows);
        $decoded = json_decode((string) $rows[0]->df_row, true);
        self::assertIsArray($decoded);
        self::assertSame('g1', $decoded['Col A'] ?? null);
        self::assertEqualsWithDelta(300.0, (float) ($decoded["\u{5408}\u{8ba1}B"] ?? 0), 0.0001);
    }

    private function seedTwoRowFileDataSource(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'src_agg_test',
            'source_name' => 'Agg src',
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
            'object_code' => 'sheet1',
            'object_name' => 'Sheet1',
            'object_type' => 'file_sheet',
            'origin_name' => 's1',
            'schema_name' => null,
            'primary_key_json' => null,
            'extra_json' => null,
            'status' => 1,
        ]);

        foreach ([['col_a', 'Col A', 0], ['col_b', 'Col B', 1]] as [$code, $name, $no]) {
            DfDataSourceField::query()->create([
                'tenant_id' => null,
                'app_id' => 1,
                'data_source_id' => $ds->id,
                'object_id' => $obj->id,
                'field_code' => $code,
                'field_name' => $name,
                'field_type' => 'varchar',
                'field_length' => 64,
                'field_scale' => null,
                'is_nullable' => 1,
                'is_primary_key' => 0,
                'is_partition_key' => 0,
                'default_value' => null,
                'sort_no' => $no,
                'status' => 1,
            ]);
        }

        $job = DfFileImportJob::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'job_no' => 'job_agg_' . bin2hex(random_bytes(8)),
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
            'parsed_rows' => 2,
            'sample_rows_json' => [
                ['Col A' => 'g1', 'Col B' => 100],
                ['Col A' => 'g1', 'Col B' => 200],
            ],
            'error_code' => null,
            'error_message' => null,
            'parsed_at' => now(),
        ]);

        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }

    private function seedFilterAggSource(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'src_rf_agg_test',
            'source_name' => 'RfAgg src',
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
            'object_code' => 'sheet1',
            'object_name' => 'Sheet1',
            'object_type' => 'file_sheet',
            'origin_name' => 's1',
            'schema_name' => null,
            'primary_key_json' => null,
            'extra_json' => null,
            'status' => 1,
        ]);
        foreach ([['col_a', 'Col A', 0], ['col_b', 'Col B', 1]] as [$code, $name, $no]) {
            DfDataSourceField::query()->create([
                'tenant_id' => null,
                'app_id' => 1,
                'data_source_id' => $ds->id,
                'object_id' => $obj->id,
                'field_code' => $code,
                'field_name' => $name,
                'field_type' => 'varchar',
                'field_length' => 64,
                'field_scale' => null,
                'is_nullable' => 1,
                'is_primary_key' => 0,
                'is_partition_key' => 0,
                'default_value' => null,
                'sort_no' => $no,
                'status' => 1,
            ]);
        }
        $job = DfFileImportJob::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'job_no' => 'job_rf_agg_'.bin2hex(random_bytes(8)),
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
            'parsed_rows' => 3,
            'sample_rows_json' => [
                ['Col A' => 'g1', 'Col B' => 100],
                ['Col A' => 'g1', 'Col B' => 200],
                ['Col A' => 'g2', 'Col B' => 999],
            ],
            'error_code' => null,
            'error_message' => null,
            'parsed_at' => now(),
        ]);
        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }
}
