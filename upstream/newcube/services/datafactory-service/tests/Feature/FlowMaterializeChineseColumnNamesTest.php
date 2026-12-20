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

class FlowMaterializeChineseColumnNamesTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'df_rt_cn_cols_test';

    public function test_save_then_materialize_chinese_labels_into_c_n_columns_with_values(): void
    {
        $this->seedChinesePreviewSource();
        $targetTable = self::TABLE;

        $svc = app(FlowCanvasSaveService::class);
        $result = $svc->save([
            'app_id' => 1,
            'flow_name' => 'cn_flow',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in1',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_cn_test',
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

        self::assertTrue(Schema::hasTable($targetTable));
        self::assertTrue(Schema::hasColumn($targetTable, 'c_0'));
        self::assertTrue(Schema::hasColumn($targetTable, 'c_1'));

        app(\App\Services\Flow\FlowOutputMaterializeService::class)->materialize(1, (int) $result['flow_id']);

        $rows = DB::table($targetTable)->orderBy('id')->get();
        self::assertCount(1, $rows);
        self::assertSame('001', (string) $rows[0]->c_0);
        self::assertSame('张三', (string) $rows[0]->c_1);

        $cfg = DB::table('df_node_output_config')->where('flow_id', $result['flow_id'])->first();
        self::assertNotNull($cfg);
        $extra = json_decode((string) $cfg->extra_json, true);
        self::assertIsArray($extra);
        self::assertArrayHasKey('column_label_to_physical', $extra);
        self::assertSame('c_0', $extra['column_label_to_physical']['学号'] ?? null);
        self::assertSame('c_1', $extra['column_label_to_physical']['姓名'] ?? null);
    }

    private function seedChinesePreviewSource(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'src_cn_test',
            'source_name' => 'CN src',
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

        foreach ([['f_no', '学号', 0], ['f_nm', '姓名', 1]] as [$code, $name, $no]) {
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
            'job_no' => 'job_cn_' . bin2hex(random_bytes(8)),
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
                ['学号' => '001', '姓名' => '张三'],
            ],
            'error_code' => null,
            'error_message' => null,
            'parsed_at' => now(),
        ]);

        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }
}
