<?php

namespace Tests\Feature;

use App\Models\DfDataSource;
use App\Models\DfDataSourceField;
use App\Models\DfDataSourceObject;
use App\Models\DfFileImportJob;
use App\Services\DataFactory\FileImportSourceDeleteService;
use App\Services\Flow\DataSourcePreviewReader;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 多企业隔离：数据源列表/字段/预览与文件导入任务按 company_id 隔离。
 */
class DataSourceCompanyIsolationTest extends TestCase
{
    use RefreshDatabase;

    public function test_http_fields_returns_404_for_cross_company(): void
    {
        $this->seedSourceForCompany(1, 'src_co_a');

        $this->withHeaders(['X-Company-Id' => '2'])
            ->getJson('/api/v1/data-sources/src_co_a/fields?app_id=1')
            ->assertStatus(404);
    }

    public function test_http_preview_returns_404_for_cross_company(): void
    {
        $this->seedSourceForCompany(1, 'src_co_b');

        $this->withHeaders(['X-Company-Id' => '2'])
            ->getJson('/api/v1/data-sources/src_co_b/preview?app_id=1')
            ->assertStatus(404)
            ->assertJsonPath('ok', false);
    }

    public function test_http_list_only_shows_own_company_sources(): void
    {
        $this->seedSourceForCompany(1, 'src_co_list_1');
        $this->seedSourceForCompany(2, 'src_co_list_2');

        $resp = $this->withHeaders(['X-Company-Id' => '1'])
            ->getJson('/api/v1/data-sources?app_id=1')
            ->assertOk();

        $codes = collect($resp->json('data'))->pluck('source_code')->all();
        self::assertContains('src_co_list_1', $codes);
        self::assertNotContains('src_co_list_2', $codes);
    }

    public function test_preview_reader_rejects_cross_company(): void
    {
        $this->seedSourceForCompany(1, 'src_co_reader');

        $this->expectException(ModelNotFoundException::class);
        app(DataSourcePreviewReader::class)->preview(1, 'src_co_reader', 2);
    }

    public function test_file_import_delete_rejects_cross_company(): void
    {
        $this->seedSourceForCompany(1, 'src_co_del', 'file');

        $this->expectException(ModelNotFoundException::class);
        app(FileImportSourceDeleteService::class)->delete(1, 'src_co_del', 2);
    }

    public function test_two_companies_can_share_same_source_code(): void
    {
        $this->seedSourceForCompany(1, 'shared_code');
        $this->seedSourceForCompany(2, 'shared_code');

        $c1 = DfDataSource::query()->where('company_id', 1)->where('source_code', 'shared_code')->count();
        $c2 = DfDataSource::query()->where('company_id', 2)->where('source_code', 'shared_code')->count();
        self::assertSame(1, $c1);
        self::assertSame(1, $c2);

        $out1 = app(DataSourcePreviewReader::class)->preview(1, 'shared_code', 1);
        $out2 = app(DataSourcePreviewReader::class)->preview(1, 'shared_code', 2);
        self::assertSame(['C1'], $out1['columns']);
        self::assertSame(['C1'], $out2['columns']);
    }

    public function test_http_parse_rejects_cross_company_job(): void
    {
        $ds = $this->seedSourceForCompany(1, 'src_co_parse');
        $job = DfFileImportJob::query()->create([
            'tenant_id' => null,
            'company_id' => 1,
            'app_id' => 1,
            'data_source_id' => $ds->id,
            'job_no' => 'FIJTEST001',
            'import_type' => 'csv',
            'file_name' => 'a.csv',
            'file_ext' => 'csv',
            'mime_type' => 'text/csv',
            'file_size' => 10,
            'storage_disk' => 'local',
            'storage_path' => 'x/a.csv',
            'storage_url' => null,
            'sheet_name' => null,
            'delimiter' => ',',
            'header_mode' => 1,
            'encoding' => null,
            'parse_status' => 'uploaded',
            'parsed_rows' => 0,
            'sample_rows_json' => null,
            'error_code' => null,
            'error_message' => null,
            'parsed_at' => null,
        ]);

        $this->withHeaders(['X-Company-Id' => '2'])
            ->postJson('/api/v1/file-import/'.$job->id.'/parse', [
                'parsed_rows' => 1,
                'columns' => [
                    ['column_name' => 'C1', 'inferred_type' => 'string'],
                ],
            ])
            ->assertStatus(404);
    }

    private function seedSourceForCompany(int $companyId, string $sourceCode, string $sourceType = 'file'): DfDataSource
    {
        if (DfDataSource::query()->where('company_id', $companyId)->where('source_code', $sourceCode)->exists()) {
            return DfDataSource::query()
                ->where('company_id', $companyId)
                ->where('source_code', $sourceCode)
                ->firstOrFail();
        }

        $ds = DfDataSource::query()->create([
            'tenant_id' => null,
            'company_id' => $companyId,
            'app_id' => 1,
            'source_code' => $sourceCode,
            'source_name' => $sourceCode,
            'source_type' => $sourceType,
            'source_category' => 'import',
            'connection_type' => 'push',
            'config_json' => ['sample_rows_json' => [['C1' => 'v'.$companyId]]],
            'status' => 1,
            'description' => null,
        ]);
        $obj = DfDataSourceObject::query()->create([
            'tenant_id' => null,
            'company_id' => $companyId,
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
            'company_id' => $companyId,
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
        ]);

        return $ds;
    }
}
