<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Services\Flow\FlowCanvasSaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * 输出物理表已存在时，保存若增加输出列，应 ALTER ADD 缺失列，避免物化 INSERT 报 Unknown column。
 */
class FlowOutputTableExtendColumnsTest extends TestCase
{
    use RefreshDatabase;

    private const TABLE = 'df_rt_feature_extend_cols_test';

    private function longLabel(string $char): string
    {
        return str_repeat($char, 70);
    }

    public function test_second_save_adds_missing_physical_columns_on_existing_result_table(): void
    {
        $this->seedFileDataSourceWithPreview();
        $targetTable = self::TABLE;

        $svc = app(FlowCanvasSaveService::class);
        $la = $this->longLabel('a');
        $lb = $this->longLabel('b');
        $lc = $this->longLabel('c');
        $ld = $this->longLabel('d');

        $baseNodes = [
            [
                'client_id' => 'in1',
                'type' => 'input',
                'name' => 'In',
                'pos_x' => 0,
                'pos_y' => 0,
                'config' => [
                    'dataset_code' => 'src_feat_extend',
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
                    'output_visible_fields' => [$la, $lb],
                    'target_table_name' => $targetTable,
                ],
            ],
        ];
        $edges = [
            [
                'from_client_id' => 'in1',
                'to_client_id' => 'out1',
            ],
        ];

        $r1 = $svc->save([
            'app_id' => 1,
            'flow_name' => 'extend_cols_flow',
            'canvas_json' => null,
            'nodes' => $baseNodes,
            'edges' => $edges,
        ]);

        self::assertTrue(Schema::hasTable($targetTable));
        self::assertTrue(Schema::hasColumn($targetTable, 'c_0'));
        self::assertTrue(Schema::hasColumn($targetTable, 'c_1'));
        self::assertFalse(Schema::hasColumn($targetTable, 'c_2'));

        $flowId = (int) $r1['flow_id'];
        $baseNodes[1]['config']['output_visible_fields'] = [$la, $lb, $lc, $ld];

        $svc->save([
            'app_id' => 1,
            'flow_id' => $flowId,
            'flow_name' => 'extend_cols_flow',
            'canvas_json' => null,
            'nodes' => $baseNodes,
            'edges' => $edges,
        ]);

        self::assertTrue(Schema::hasColumn($targetTable, 'c_2'));
        self::assertTrue(Schema::hasColumn($targetTable, 'c_3'));
    }

    private function seedFileDataSourceWithPreview(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'src_feat_extend',
            'source_name' => 'Feat extend',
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
            'job_no' => 'job_feat_ext_' . bin2hex(random_bytes(8)),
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
}
