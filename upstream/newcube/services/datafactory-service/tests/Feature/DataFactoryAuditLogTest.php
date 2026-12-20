<?php

namespace Tests\Feature;

use App\Models\DfDataFactoryAuditLog;
use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportColumn;
use App\Models\DfFileImportJob;
use App\Models\DfFlowSchedule;
use App\Services\DataFactory\FileImportSourceDeleteService;
use App\Services\DataFactory\FlowScheduleService;
use App\Services\Flow\FlowCanvasSaveService;
use App\Services\Flow\FlowCopyService;
use App\Services\Flow\FlowPublishService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DataFactoryAuditLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_publish_writes_flow_publish_audit(): void
    {
        $this->seedPublishableSource();
        $saved = app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => 'audit_pub',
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
                        'target_table_name' => 'df_rt_audit_pub',
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in1', 'to_client_id' => 'out1'],
            ],
        ]);
        $flowId = (int) $saved['flow_id'];

        app(FlowPublishService::class)->publish(1, $flowId, 7, '10.0.0.1');

        $log = DfDataFactoryAuditLog::query()
            ->where('action', 'flow.publish')
            ->where('entity_id', $flowId)
            ->first();
        self::assertNotNull($log);
        self::assertSame(7, (int) $log->operator_id);
        self::assertSame('10.0.0.1', $log->request_ip);
        self::assertSame(1, $log->detail_json['publish_version'] ?? null);
    }

    public function test_copy_writes_flow_copy_audit(): void
    {
        $this->seedMinimalSource();
        $saved = $this->saveMinimalFlow('audit_copy_src');
        $srcId = (int) $saved['flow_id'];

        $newFlow = app(FlowCopyService::class)->copy(1, $srcId, 8, null, '10.0.0.2');

        $log = DfDataFactoryAuditLog::query()
            ->where('action', 'flow.copy')
            ->where('entity_id', (int) $newFlow->id)
            ->first();
        self::assertNotNull($log);
        self::assertSame($srcId, $log->detail_json['source_flow_id'] ?? null);
        self::assertSame('audit_copy_src', $log->detail_json['source_flow_name'] ?? null);
    }

    public function test_schedule_save_writes_flow_schedule_update_audit(): void
    {
        $this->seedMinimalSource();
        $saved = $this->saveMinimalFlow('audit_sched');
        $flowId = (int) $saved['flow_id'];

        app(FlowScheduleService::class)->save(1, $flowId, null, 9, [
            'is_enabled' => true,
            'preset_key' => 'hourly',
        ], '10.0.0.3');

        $log = DfDataFactoryAuditLog::query()
            ->where('action', 'flow.schedule.update')
            ->where('entity_id', $flowId)
            ->first();
        self::assertNotNull($log);
        self::assertTrue($log->detail_json['is_enabled'] ?? false);
        self::assertSame('hourly', $log->detail_json['preset_key'] ?? null);
        self::assertNotNull(DfFlowSchedule::query()->where('flow_id', $flowId)->first());
    }

    public function test_datasource_delete_writes_audit(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'audit_del_src',
            'source_name' => '待删文件源',
            'source_type' => 'file',
            'source_category' => 'import',
            'connection_type' => 'push',
            'config_json' => [],
            'status' => 1,
            'description' => null,
        ]);

        app(FileImportSourceDeleteService::class)->delete(1, 'audit_del_src', null, 10, '10.0.0.4');

        $log = DfDataFactoryAuditLog::query()
            ->where('action', 'datasource.delete')
            ->where('entity_id', (int) $ds->id)
            ->first();
        self::assertNotNull($log);
        self::assertSame('audit_del_src', $log->detail_json['source_code'] ?? null);
        self::assertSame(0, (int) DfDataSource::query()->find($ds->id)?->status);
    }

    public function test_file_import_confirm_writes_submit_audit(): void
    {
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'company_id' => 1,
            'app_id' => 1,
            'source_code' => 'audit_fi_src',
            'source_name' => '导入源',
            'source_type' => 'file',
            'source_category' => 'import',
            'connection_type' => 'push',
            'config_json' => [],
            'status' => 1,
            'description' => null,
        ]);
        $job = DfFileImportJob::query()->create([
            'tenant_id' => null,
            'company_id' => 1,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'job_no' => 'FIJTESTAUDIT1',
            'import_type' => 'csv',
            'file_name' => 'sample.csv',
            'file_ext' => 'csv',
            'mime_type' => 'text/csv',
            'file_size' => 1,
            'storage_disk' => 'local',
            'storage_path' => 'imports/sample.csv',
            'storage_url' => null,
            'sheet_name' => null,
            'delimiter' => ',',
            'header_mode' => 1,
            'encoding' => 'utf-8',
            'parse_status' => 'success',
            'parsed_rows' => 12,
            'parsed_at' => now(),
        ]);
        DfFileImportColumn::query()->create([
            'tenant_id' => null,
            'company_id' => 1,
            'app_id' => 1,
            'import_job_id' => $job->id,
            'data_source_id' => $ds->id,
            'column_code' => 'col_a',
            'column_name' => '列A',
            'inferred_type' => 'string',
            'is_nullable' => 1,
            'sort_no' => 1,
        ]);

        $this->postJson('/api/v1/file-import/'.$job->id.'/confirm', [], [
            'X-Company-Id' => '1',
            'X-Operator-Id' => '11',
        ])->assertOk();

        $log = DfDataFactoryAuditLog::query()
            ->where('action', 'file_import.submit')
            ->where('entity_id', (int) $ds->id)
            ->first();
        self::assertNotNull($log);
        self::assertSame(11, (int) $log->operator_id);
        self::assertSame('sample.csv', $log->detail_json['file_name'] ?? null);
        self::assertSame(1, $log->detail_json['field_count'] ?? null);
    }

    private function saveMinimalFlow(string $name): array
    {
        return app(FlowCanvasSaveService::class)->save([
            'app_id' => 1,
            'flow_name' => $name,
            'canvas_json' => null,
            'nodes' => [
                [
                    'client_id' => 'in_a',
                    'type' => 'input',
                    'name' => 'In',
                    'pos_x' => 0,
                    'pos_y' => 0,
                    'config' => [
                        'dataset_code' => 'src_audit_test',
                        'select_field_codes' => ['c1'],
                    ],
                ],
                [
                    'client_id' => 'out_a',
                    'type' => 'output',
                    'name' => 'Out',
                    'pos_x' => 1,
                    'pos_y' => 0,
                    'config' => [
                        'output_visible_fields' => ['c1'],
                        'target_table_name' => 'df_rt_audit_'.$name,
                    ],
                ],
            ],
            'edges' => [
                ['from_client_id' => 'in_a', 'to_client_id' => 'out_a'],
            ],
        ]);
    }

    private function seedPublishableSource(): void
    {
        if (DfDataSource::query()->where('source_code', 'src_pub_test')->exists()) {
            return;
        }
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
        foreach (['col_a' => 'Col A', 'col_b' => 'Col B'] as $code => $name) {
            DfDataSourceField::query()->create([
                'tenant_id' => null,
                'app_id' => 1,
                'data_source_id' => $ds->id,
                'object_id' => $obj->id,
                'field_code' => $code,
                'field_name' => $name,
                'field_type' => 'string',
                'field_length' => null,
                'field_scale' => null,
                'is_nullable' => 1,
                'is_primary_key' => 0,
                'is_partition_key' => 0,
                'default_value' => null,
                'sort_no' => $code === 'col_a' ? 1 : 2,
                'status' => 1,
                'created_by' => null,
                'updated_by' => null,
            ]);
        }
        $job = DfFileImportJob::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'job_no' => 'FIJTESTAUDITPUB',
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
            'parsed_at' => now(),
        ]);
        $ds->config_json = ['active_import_job_id' => (int) $job->id];
        $ds->save();
    }

    private function seedMinimalSource(): void
    {
        if (DfDataSource::query()->where('source_code', 'src_audit_test')->exists()) {
            return;
        }
        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'app_id' => 1,
            'source_code' => 'src_audit_test',
            'source_name' => 'Audit src',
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
