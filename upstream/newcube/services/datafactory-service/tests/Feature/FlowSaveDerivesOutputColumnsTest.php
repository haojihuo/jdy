<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Services\Flow\FlowCanvasSaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FlowSaveDerivesOutputColumnsTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'df_rt_feature_out_cols_test';

    public function test_save_with_empty_output_visible_fields_creates_wide_table_then_materialize_inserts_rows(): void
    {
        $this->seedFileDataSourceWithPreview();
        $targetTable = self::TABLE;

        $svc = app(FlowCanvasSaveService::class);
        $result = $svc->save([
            'app_id' => 1,
            'flow_name' => 'feature_flow',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_feat_test',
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
                [
                    'from_client_id' => 'in1',
                    'to_client_id' => 'out1',
                ],
            ],
        ]);

        self::assertArrayHasKey('flow_id', $result);
        self::assertTrue(Schema::hasTable($targetTable));

        self::assertTrue(Schema::hasColumn($targetTable, 'col_a'));
        self::assertTrue(Schema::hasColumn($targetTable, 'col_b'));
        self::assertTrue(Schema::hasColumn($targetTable, 'df_row'));

        app(\App\Services\Flow\FlowOutputMaterializeService::class)->materialize(1, (int) $result['flow_id']);

        $rows = DB::table($targetTable)->orderBy('id')->get();
        self::assertCount(1, $rows);
        self::assertSame('x', $rows[0]->col_a);
        self::assertSame('9', $rows[0]->col_b);
        self::assertNotNull($rows[0]->df_row);

        $rt = DB::table('df_result_tables')->where('app_id', 1)->where('flow_id', $result['flow_id'])->first();
        self::assertNotNull($rt);
        $fields = DB::table('df_result_table_fields')
            ->where('result_table_id', $rt->id)
            ->orderBy('sort_no')
            ->get();
        $byCode = $fields->keyBy('field_code');
        self::assertSame('Col A', (string) ($byCode['col_a']->field_name ?? ''));
        self::assertSame('Col B', (string) ($byCode['col_b']->field_name ?? ''));
    }

    /** select_fields_json 存 field_code 时，保存后显式物化必须与预览一致（不能因 code/name 不匹配而整行空值）。 */
    public function test_save_with_select_field_codes_then_materialize_non_null_values(): void
    {
        $this->seedFileDataSourceWithPreview();
        $targetTable = 'df_rt_feature_out_codes_test';

        $svc = app(FlowCanvasSaveService::class);
        $result = $svc->save([
            'app_id' => 1,
            'flow_name' => 'feature_flow_codes',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_feat_test',
                        'select_field_codes' => ['col_a'],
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
                [
                    'from_client_id' => 'in1',
                    'to_client_id' => 'out1',
                ],
            ],
        ]);

        self::assertArrayHasKey('flow_id', $result);
        self::assertTrue(Schema::hasTable($targetTable));

        app(\App\Services\Flow\FlowOutputMaterializeService::class)->materialize(1, (int) $result['flow_id']);

        $rows = DB::table($targetTable)->orderBy('id')->get();
        self::assertCount(1, $rows);
        self::assertSame('x', $rows[0]->col_a);
        self::assertNotNull($rows[0]->df_row);
        $decoded = json_decode((string) $rows[0]->df_row, true);
        self::assertIsArray($decoded);
        self::assertSame('x', $decoded['Col A'] ?? null);
    }

    public function test_null_zero_empty_and_duplicate_rows_materialize_current_behavior(): void
    {
        $this->seedHighRiskFileSource();
        $targetTable = 'df_rt_feature_high_risk_vals';
        $svc = app(FlowCanvasSaveService::class);
        $result = $svc->save([
            'app_id' => 1,
            'flow_name' => 'high_risk_vals',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_high_risk_vals',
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
        app(\App\Services\Flow\FlowOutputMaterializeService::class)->materialize(1, (int) $result['flow_id']);
        $rows = DB::table($targetTable)->orderBy('id')->get();
        self::assertCount(5, $rows);
        $decoded = [];
        foreach ($rows as $row) {
            $decoded[] = json_decode((string) $row->df_row, true);
        }
        $qtys = array_map(static fn ($r) => $r['Qty'] ?? null, $decoded);
        self::assertContains(0, $qtys);
        self::assertContains(null, $qtys);
        self::assertTrue(in_array('', $qtys, true) || in_array(null, $qtys, true));
        $amts = array_map(static fn ($r) => $r['Amt'] ?? null, $decoded);
        self::assertTrue(in_array(-3.14, $amts, false) || in_array('-3.14', $amts, true));
    }

    private function seedFileDataSourceWithPreview(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'src_feat_test',
            'source_name' => 'Feat src',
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
            'job_no' => 'job_feat_' . bin2hex(random_bytes(8)),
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
                ['Col A' => 'x', 'Col B' => 9],
            ],
            'error_code' => null,
            'error_message' => null,
            'parsed_at' => now(),
        ]);

        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }

    private function seedHighRiskFileSource(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'src_high_risk_vals',
            'source_name' => 'High risk vals',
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
        foreach ([['wo', 'Wo', 0], ['amt', 'Amt', 1], ['qty', 'Qty', 2]] as [$code, $name, $no]) {
            DfDataSourceField::query()->create([
                'tenant_id' => null,
                'app_id' => 1,
                'data_source_id' => $ds->id,
                'object_id' => $obj->id,
                'field_code' => $code,
                'field_name' => $name,
                'field_type' => $code === 'amt' ? 'decimal' : 'string',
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
            'job_no' => 'job_hr_'.bin2hex(random_bytes(8)),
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
            'parsed_rows' => 5,
            'sample_rows_json' => [
                ['Wo' => "\u{5de5}\u{5355}A", 'Amt' => '12.50', 'Qty' => 1],
                ['Wo' => "\u{5de5}\u{5355}A", 'Amt' => 0, 'Qty' => 0],
                ['Wo' => "\u{5de5}\u{5355}B", 'Amt' => null, 'Qty' => null],
                ['Wo' => '', 'Amt' => -3.14, 'Qty' => ''],
                ['Wo' => "\u{5de5}\u{5355}C", 'Amt' => '12.50', 'Qty' => '0'],
            ],
            'error_code' => null,
            'error_message' => null,
            'parsed_at' => now(),
        ]);
        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }
}
