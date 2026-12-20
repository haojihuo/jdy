<?php

namespace Tests\Unit\Jdy2Billing;

use App\Jdy2Billing\BillingDenied;
use App\Jdy2Billing\CubeSystemQuota;
use App\Jdy2Billing\SeatQuota;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（套餐钱包 C 包）：company-service 的成员名额、系统数改读 billing 权益。
 * 租户库用 sqlite 内存库代替（lockForUpdate 在 sqlite 下是空操作，不影响计数口径）。
 */
class SeatQuotaTest extends TestCase
{
    private const BASE = 'http://billing.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'jdy2_billing.enabled' => true,
            'jdy2_billing.url' => self::BASE,
            'jdy2_billing.token' => 'test-token',
            'services.users.base_url' => 'http://users.test',
            'database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        ]);
        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $schema = Schema::connection(TenantConnectionManager::MYSQL_CONNECTION);
        $schema->create('iam_user', function (Blueprint $t): void {
            $t->id();
            $t->unsignedBigInteger('company_id');
            $t->unsignedBigInteger('user_id');
            $t->string('permission_level');
            $t->timestamps();
            $t->softDeletes();
        });
        $schema->create('system_apps', function (Blueprint $t): void {
            $t->id();
            $t->string('name')->nullable();
        });
    }

    private function seat(int $userId, string $level = 'employee', bool $deleted = false): int
    {
        return (int) DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table('iam_user')->insertGetId([
            'company_id' => 7, 'user_id' => $userId, 'permission_level' => $level,
            'deleted_at' => $deleted ? now() : null, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function fakeBilling(int $employeeLimit, array $usersBatch = [], int $checkStatus = 402): void
    {
        Http::fake([
            self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(BillingGateTest::ent([
                'max_employees' => ['type' => 'STOCK', 'limit' => $employeeLimit],
                'max_admins' => ['type' => 'STOCK', 'limit' => -1],
                'max_cube_systems' => ['type' => 'STOCK', 'limit' => 1],
            ])),
            self::BASE.'/api/v1/internal/billing/check' => Http::response(BillingGateTest::quotaBody(), $checkStatus),
            'http://users.test/*' => Http::response(['items' => $usersBatch]),
        ]);
    }

    public function test_allows_under_limit_without_asking_users_service(): void
    {
        $this->fakeBilling(3);
        $this->seat(101);
        $this->seat(102);
        $this->seat(103, 'employee', true); // 软删除不算

        $this->assertTrue(SeatQuota::allows(7, 'employee'));
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'users.test'));
    }

    public function test_frozen_members_do_not_count(): void
    {
        $this->fakeBilling(2, [
            ['id' => 101, 'member_status' => 'active'],
            ['id' => 102, 'member_status' => 'frozen'],
        ]);
        $this->seat(101);
        $this->seat(102);

        $this->assertTrue(SeatQuota::allows(7, 'employee'));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/check'));
    }

    public function test_full_passes_billing_402_through(): void
    {
        $this->fakeBilling(2, [
            ['id' => 101, 'member_status' => 'active'],
            ['id' => 102, 'member_status' => 'active'],
        ]);
        $this->seat(101);
        $this->seat(102);

        try {
            SeatQuota::allows(7, 'employee');
            $this->fail('expected BillingDenied');
        } catch (BillingDenied $e) {
            $this->assertSame(402, $e->status);
            $this->assertSame(BillingGateTest::quotaBody(), $e->body);
        }
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/check') && $r['current'] === 2);
    }

    public function test_updating_member_excludes_self(): void
    {
        $this->fakeBilling(2);
        $self = $this->seat(101);
        $this->seat(102);

        $this->assertTrue(SeatQuota::allows(7, 'employee', $self));
    }

    public function test_unlimited_meter_and_budget(): void
    {
        $this->fakeBilling(3);
        $this->seat(201, 'admin');
        $this->seat(101);

        $this->assertTrue(SeatQuota::allows(7, 'admin'));
        $this->assertNull(SeatQuota::budget(7, 'admin'));
        $this->assertSame(['remaining' => 2, 'limit' => 3], SeatQuota::budget(7, 'employee'));
    }

    public function test_billing_unreachable_falls_back_to_upstream(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->seat(101);

        $this->assertFalse(SeatQuota::allows(7, 'employee'));
        $this->assertFalse(SeatQuota::budget(7, 'employee'));
        $this->assertFalse(CubeSystemQuota::allows(7));
    }

    public function test_billing_unconfigured_falls_back_to_upstream(): void
    {
        config(['jdy2_billing.token' => '']);
        Http::fake();

        $this->assertFalse(SeatQuota::allows(7, 'employee'));
        Http::assertNothingSent();
    }

    public function test_cube_systems(): void
    {
        $this->fakeBilling(3);
        $this->assertTrue(CubeSystemQuota::allows(7));

        DB::connection(TenantConnectionManager::MYSQL_CONNECTION)->table('system_apps')->insert(['name' => 'a']);
        $this->expectException(BillingDenied::class);
        CubeSystemQuota::allows(7);
    }
}
