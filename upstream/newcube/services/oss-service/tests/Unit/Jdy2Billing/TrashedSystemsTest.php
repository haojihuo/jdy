<?php

namespace Tests\Unit\Jdy2Billing;

use App\Jdy2Billing\StorageQuota;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** jdy2 overlay 新增测试（契约 product/60 §5）：已删除系统的附件不占空间，其余口径不变。 */
class TrashedSystemsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.driver' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'jdy2_oss.internal_token' => 'k', 'jdy2_oss.internal_token_enforce' => true]);
        DB::purge('sqlite');
        Schema::create('oss_files', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('enterprise_id');
            $t->string('biz_domain')->nullable();
            $t->string('biz_id')->nullable();
            $t->unsignedBigInteger('size')->default(0);
            $t->timestamps();
            $t->softDeletes();
        });
        foreach ([[7, 'cube-form', '1-5-field', 100, null], [7, 'cube-form', '1-6-field', 20, now()], [7, 'cube-form', '11-5-field', 1000, null],
            [7, 'avatar', '1-x', 3000, null], [7, null, null, 5000, null], [8, 'cube-form', '1-5-field', 70000, null]] as [$c, $d, $b, $n, $del]) {
            DB::table('oss_files')->insert(['enterprise_id' => $c, 'biz_domain' => $d, 'biz_id' => $b, 'size' => $n, 'deleted_at' => $del]);
        }
    }

    private function old(int $company): int
    {
        return (int) DB::table('oss_files')->where('enterprise_id', $company)->sum('size');
    }

    public function test_same_as_before_until_a_system_is_deleted(): void
    {
        $this->assertSame($this->old(7), StorageQuota::usedBytes(7)); // 表还没建
        (require base_path('database/migrations/2026_12_24_100000_create_jdy2_trashed_systems.php'))->up();
        $this->assertSame($this->old(7), StorageQuota::usedBytes(7));
    }

    public function test_delete_frees_only_that_system_and_recover_takes_it_back(): void
    {
        (require base_path('database/migrations/2026_12_24_100000_create_jdy2_trashed_systems.php'))->up();
        $url = '/api/v1/internal/jdy2/oss/trashed-systems';
        $h = ['X-Internal-Service-Token' => 'k'];
        for ($i = 0; $i < 2; $i++) { // 重复通知不出错、不重复减
            $this->postJson($url, ['company_id' => 7, 'system_id' => 1, 'gone' => true], $h)->assertOk()->assertExactJson(['file_count' => 2, 'file_bytes' => 120]);
        }
        $this->assertSame($this->old(7) - 120, StorageQuota::usedBytes(7)); // 11 号系统、别的业务的附件不受影响
        $this->assertSame($this->old(8), StorageQuota::usedBytes(8)); // 别的企业同一个系统号不受影响
        $this->getJson($url.'?company_id=7&system_id=1', $h)->assertOk()->assertExactJson(['used_bytes' => $this->old(7) - 120, 'file_count' => 2, 'file_bytes' => 120]);

        $this->postJson($url, ['company_id' => 7, 'system_id' => 1, 'gone' => false], $h)->assertOk();
        $this->assertSame($this->old(7), StorageQuota::usedBytes(7));
    }

    public function test_needs_the_internal_token(): void
    {
        // 测试里 HTTP 内核比 Provider 晚起，会把 Provider 挂的中间件冲掉；这里照线上的样子补挂
        $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
        \Illuminate\Support\Facades\Route::pushMiddlewareToGroup('api', \App\Http\Middleware\Jdy2OssServiceGuard::class);
        $this->postJson('/api/v1/internal/jdy2/oss/trashed-systems', ['company_id' => 7, 'system_id' => 1, 'gone' => true])->assertStatus(403);
    }
}
