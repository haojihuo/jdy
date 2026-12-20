<?php

namespace Tests\Unit\Jdy2Billing;

use App\Http\Middleware\Jdy2BillingOssQuota;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（套餐钱包 C 包）：上传前的单文件大小、企业总存储拦截。
 */
class OssQuotaMiddlewareTest extends TestCase
{
    private const BASE = 'http://billing.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_billing.enabled' => true, 'jdy2_billing.url' => self::BASE, 'jdy2_billing.token' => 't']);
        // 用内存库：phpunit.xml 的 sqlite 指向一个不存在的文件
        $conn = (new \App\Models\OssFile)->getConnectionName() ?? (string) config('database.default');
        config(["database.connections.$conn.driver" => 'sqlite', "database.connections.$conn.database" => ':memory:']);
        DB::purge($conn);
        if (! Schema::connection($conn)->hasTable('oss_files')) {
            Schema::connection($conn)->create('oss_files', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('enterprise_id');
                $t->unsignedBigInteger('size')->default(0);
                $t->timestamps();
                $t->softDeletes();
            });
        }
    }

    private function upload(int $kb): \Symfony\Component\HttpFoundation\Response
    {
        $req = Request::create('/api/v1/oss/files', 'POST', ['enterprise_id' => 7], [], ['file' => UploadedFile::fake()->create('a.pdf', $kb)]);
        $req->headers->set('X-Company-Id', '7');

        return (new Jdy2BillingOssQuota)->handle($req, fn () => response()->json(['id' => 1], 201));
    }

    private function fake(int $singleMb, int $storageMb, array $deny): void
    {
        Http::fake([
            self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => [
                'exempt' => false, 'enforce' => true, 'features' => [],
                'meters' => ['single_file_mb' => ['type' => 'CAP', 'limit' => $singleMb], 'storage_mb' => ['type' => 'STOCK', 'limit' => $storageMb]],
            ]]),
            self::BASE.'/api/v1/internal/billing/check' => Http::response($deny, 402),
        ]);
    }

    public function test_within_limits_passes(): void
    {
        $this->fake(1, 10, []);
        $this->assertSame(201, $this->upload(500)->getStatusCode());
        Http::assertNotSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/check'));
    }

    public function test_single_file_over_cap_returns_402_verbatim(): void
    {
        $deny = ['code' => 'QUOTA_EXCEEDED', 'message' => '单文件超限', 'data' => ['meter' => 'single_file_mb', 'limit' => 1, 'used' => 0, 'need' => 2, 'unit' => 'MB', 'can_overage' => false, 'upgrade_to' => 'BASIC']];
        $this->fake(1, 10, $deny);

        $res = $this->upload(1500);
        $this->assertSame(402, $res->getStatusCode());
        $this->assertSame($deny, json_decode((string) $res->getContent(), true));
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/check') && $r['meter'] === 'single_file_mb' && $r['qty'] === 2);
    }

    public function test_storage_full_asks_billing_with_current(): void
    {
        $deny = ['code' => 'QUOTA_EXCEEDED', 'message' => '存储已满', 'data' => ['meter' => 'storage_mb']];
        $this->fake(100, 2, $deny);
        DB::connection((new \App\Models\OssFile)->getConnectionName() ?? (string) config('database.default'))->table('oss_files')->insert(['enterprise_id' => 7, 'size' => 2 * 1048576, 'deleted_at' => now()]);

        $this->assertSame(402, $this->upload(10)->getStatusCode());
        Http::assertSent(fn (ClientRequest $r) => str_ends_with($r->url(), '/check') && $r['meter'] === 'storage_mb' && $r['current'] === 2 && $r['qty'] === 1);
    }

    public function test_billing_down_lets_upload_through(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->assertSame(201, $this->upload(5000)->getStatusCode());
    }
}
