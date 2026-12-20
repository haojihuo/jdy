<?php

namespace Tests\Unit\Jdy2Billing;

use App\Domain\Oss\LocalStorageAdapter;
use App\Support\Jdy2UploadLimit;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * 单文件上限跟着套餐走（overlay 新增文件）；落盘按流写。
 */
class UploadLimitTest extends TestCase
{
    private const BASE = 'http://billing.test';

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['jdy2_billing.enabled' => true, 'jdy2_billing.url' => self::BASE, 'jdy2_billing.token' => 't', 'jdy2_oss.upload_hard_max_mb' => 1024]);
    }

    private function plan(int $companyId, int $singleMb, bool $exempt = false): void
    {
        Http::fake([self::BASE.'/api/v1/internal/billing/entitlements/'.$companyId => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => [
            'exempt' => $exempt, 'enforce' => true, 'features' => [],
            'meters' => ['single_file_mb' => ['type' => 'CAP', 'limit' => $singleMb]],
        ]])]);
    }

    public function test_limit_follows_the_plan(): void
    {
        $this->plan(101, 200);
        $this->assertSame(200, Jdy2UploadLimit::megabytes(101));
        $this->assertSame([204800, '单个文件不能超过 200MB'], [Jdy2UploadLimit::rule(101)[0], Jdy2UploadLimit::rule(101)[1]['file.max']]);
    }

    public function test_unlimited_or_exempt_is_capped_by_platform(): void
    {
        $this->plan(102, -1);
        $this->assertSame(1024, Jdy2UploadLimit::megabytes(102));
        $this->plan(103, 20, true);
        $this->assertSame(1024, Jdy2UploadLimit::megabytes(103));
        config(['jdy2_oss.upload_hard_max_mb' => 300]);
        $this->plan(104, 1024);
        $this->assertSame(300, Jdy2UploadLimit::megabytes(104));
    }

    public function test_falls_back_to_20mb_without_billing(): void
    {
        Http::fake([self::BASE.'/*' => Http::response('', 500)]);
        $this->assertSame(20, Jdy2UploadLimit::megabytes(105));
        $this->assertSame(20, Jdy2UploadLimit::megabytes(0));
    }

    public function test_adapter_writes_a_stream(): void
    {
        Storage::fake('public');
        $tmp = tmpfile();
        fwrite($tmp, 'stream-body');
        rewind($tmp);
        (new LocalStorageAdapter('public'))->put('a/b.txt', $tmp, ['visibility' => 'private']);
        $this->assertSame('stream-body', Storage::disk('public')->get('a/b.txt'));
    }

    public function test_adapter_reports_write_failure(): void
    {
        $disk = \Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);
        $disk->shouldReceive('put')->andReturn(false);
        Storage::shouldReceive('disk')->andReturn($disk);
        $this->expectException(\RuntimeException::class);
        (new LocalStorageAdapter('public'))->put('a/b.txt', 'x');
    }
}
