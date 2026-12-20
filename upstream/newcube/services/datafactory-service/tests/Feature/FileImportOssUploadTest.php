<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class FileImportOssUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_upload_registers_import_job_from_oss_file_id(): void
    {
        config(['datafactory.oss_url' => 'http://oss.test']);

        Http::fake([
            'http://oss.test/api/v1/oss/files/42' => Http::response([
                'id' => 42,
                'enterprise_id' => 1,
                'biz_domain' => 'data-factory',
                'object_key' => 'enterprise/1/sample.csv',
                'origin_filename' => 'sample.csv',
                'mime_type' => 'text/csv',
                'size' => 128,
                'status' => 'active',
            ], 200),
        ]);

        $resp = $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/file-import/upload', [
                'app_id' => 1,
                'source_name' => '测试 CSV',
                'import_type' => 'csv',
                'header_mode' => 1,
                'delimiter' => ',',
                'oss_file_id' => 42,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $jobId = (int) $resp->json('data.job_id');
        self::assertGreaterThan(0, $jobId);

        $this->assertDatabaseHas('df_file_import_jobs', [
            'id' => $jobId,
            'company_id' => 1,
            'storage_disk' => 'oss',
            'storage_path' => '42',
            'file_name' => 'sample.csv',
        ]);
    }

    public function test_upload_rejects_cross_company_oss_file(): void
    {
        config(['datafactory.oss_url' => 'http://oss.test']);

        Http::fake([
            'http://oss.test/api/v1/oss/files/99' => Http::response([
                'id' => 99,
                'enterprise_id' => 2,
                'biz_domain' => 'data-factory',
                'object_key' => 'enterprise/2/other.csv',
                'origin_filename' => 'other.csv',
                'mime_type' => 'text/csv',
                'size' => 64,
                'status' => 'active',
            ], 200),
        ]);

        $this->withHeaders(['X-Company-Id' => '1'])
            ->postJson('/api/v1/file-import/upload', [
                'app_id' => 1,
                'source_name' => '跨企业',
                'import_type' => 'csv',
                'oss_file_id' => 99,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['oss_file_id']);
    }
}
