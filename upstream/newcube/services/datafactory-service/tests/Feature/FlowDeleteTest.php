<?php

namespace Tests\Feature;

use App\Models\DfDataFactoryAuditLog;
use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFlow;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\FlowDeleteService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FlowDeleteTest extends TestCase
{
    use DatabaseMigrations;

    public function test_delete_flow_removes_metadata_and_writes_audit(): void
    {
        $this->seedMinimalSource();

        $svc = app(FlowCanvasSaveService::class);
        $saved = $svc->save([
            'app_id' => 1,
            'flow_name' => '待删除流',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in_del',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_del_test',
                        'select_field_codes' => ['c1'],
                    ],
                ],
                [
                    'client_id' => 'out_del',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'output_visible_fields' => ['c1'],
                        'target_table_name' => 'df_rt_delete_feat_test',
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in_del', 'to_client_id' => 'out_del'],
            ],
        ], 1);

        $flowId = (int) $saved['flow_id'];
        self::assertTrue(Schema::hasTable('df_rt_delete_feat_test'));

        $this->withHeaders(['X-Company-Id' => '1'])
            ->deleteJson('/api/v1/flows/'.$flowId, [
                'app_id' => 1,
                'drop_physical_tables' => true,
            ])->assertOk()->assertJsonPath('ok', true);

        self::assertNull(DfFlow::query()->find($flowId));
        self::assertFalse(Schema::hasTable('df_rt_delete_feat_test'));

        $log = DfDataFactoryAuditLog::query()->where('action', 'flow.delete')->where('entity_id', $flowId)->first();
        self::assertNotNull($log);
        self::assertSame('待删除流', $log->detail_json['flow_name'] ?? null);
    }

    public function test_delete_flow_service_without_drop_keeps_physical_table(): void
    {
        $this->seedMinimalSource();

        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => '仅元数据删除',
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in2',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_del_test',
                        'select_field_codes' => ['c1'],
                    ],
                ],
                [
                    'client_id' => 'out2',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'output_visible_fields' => ['c1'],
                        'target_table_name' => 'df_rt_delete_nodrop_test',
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in2', 'to_client_id' => 'out2'],
            ],
        ], 1);
        $flowId = (int) $saved['flow_id'];
        self::assertTrue(Schema::hasTable('df_rt_delete_nodrop_test'));

        app(FlowDeleteService::class)->delete(1, $flowId, 1, null, false, '127.0.0.1');

        self::assertNull(DfFlow::query()->find($flowId));
        self::assertTrue(Schema::hasTable('df_rt_delete_nodrop_test'));
        Schema::dropIfExists('df_rt_delete_nodrop_test');
    }

    private function seedMinimalSource(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'src_del_test',
            'source_name' => 'Del src',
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
            'field_code' => 'c1',
            'field_name' => 'C1',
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
    }
}
