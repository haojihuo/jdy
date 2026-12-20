<?php

namespace Tests\Unit\Jdy2Billing;

use App\Jdy2Billing\BillingDenied;
use App\Jdy2Billing\DataFactoryQuota;
use App\Jdy2Billing\PendingUsage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（套餐钱包 C 包）：数据工厂卡片数、运行次数、最短调度间隔。
 */
class DataFactoryQuotaTest extends TestCase
{
    private const BASE = 'http://billing.test';

    protected function setUp(): void
    {
        parent::setUp();
        config(['jdy2_billing.enabled' => true, 'jdy2_billing.url' => self::BASE, 'jdy2_billing.token' => 't']);
        // 用内存库：phpunit.xml 的 sqlite 指向一个不存在的文件
        $conn = (new \App\Models\DfFlow)->getConnectionName() ?? (string) config('database.default');
        config(["database.connections.$conn.driver" => 'sqlite', "database.connections.$conn.database" => ':memory:']);
        DB::purge($conn);
        if (! Schema::connection($conn)->hasTable('df_flows')) {
            Schema::connection($conn)->create('df_flows', function (Blueprint $t): void {
                $t->id();
                $t->unsignedBigInteger('company_id')->nullable();
            });
        }
        @unlink(PendingUsage::path());
    }

    protected function tearDown(): void
    {
        @unlink(PendingUsage::path());
        parent::tearDown();
    }

    private function fake(int $cards, int $minMinutes, int $checkStatus = 402, ?int $commitStatus = 200, int $runsUsed = 0): void
    {
        Http::fake([
            self::BASE.'/api/v1/internal/billing/entitlements/7' => Http::response(['code' => 'OK', 'message' => 'ok', 'data' => [
                'exempt' => false, 'enforce' => true, 'features' => [],
                'meters' => [
                    'data_factory_cards' => ['type' => 'STOCK', 'limit' => $cards],
                    'df_min_schedule_minutes' => ['type' => 'CAP', 'limit' => $minMinutes],
                    'df_runs' => ['type' => 'FLOW', 'limit' => 100, 'used' => $runsUsed],
                ],
            ]]),
            self::BASE.'/api/v1/internal/billing/check' => Http::response(['code' => 'QUOTA_EXCEEDED', 'message' => 'x', 'data' => ['meter' => 'm']], $checkStatus),
            self::BASE.'/api/v1/internal/billing/commit' => Http::response(
                $commitStatus === 200 ? ['code' => 'OK', 'message' => 'ok', 'data' => []] : ['code' => 'QUOTA_EXCEEDED', 'message' => '运行次数用完', 'data' => ['meter' => 'df_runs']],
                $commitStatus
            ),
        ]);
    }

    public function test_card_usage_reads_limit_from_entitlements(): void
    {
        $this->fake(2, 30);
        DB::connection((new \App\Models\DfFlow)->getConnectionName() ?? (string) config('database.default'))->table('df_flows')->insert([['company_id' => 7], ['company_id' => 7], ['company_id' => 8]]);

        $u = DataFactoryQuota::cardUsage(7);
        $this->assertSame(2, $u['used']);
        $this->assertSame(2, $u['limit']);
        $this->assertFalse($u['can_create']);

        $this->expectException(BillingDenied::class);
        DataFactoryQuota::allowsNewCard(7);
    }

    public function test_card_falls_back_when_billing_down(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));
        $this->assertNull(DataFactoryQuota::cardUsage(7));
        $this->assertFalse(DataFactoryQuota::allowsNewCard(7));
    }

    public function test_run_commits_with_run_no_as_idempotency_key(): void
    {
        $this->fake(2, 30);
        $pending = 'pending';
        $failed = 'failed';
        $running = 'running';
        DataFactoryQuota::consumeRun(7, 9, 'run_abc', $pending, 3);
        DataFactoryQuota::consumeRun(7, 9, 'run_blocked', $failed, 3); // 被拦下的记录不计
        DataFactoryQuota::consumeRun(null, 9, 'run_legacy', $running, null);

        // 记账不带 strict（事后记账），只发一次 commit；额度内不问 /check
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/commit') && $r['meter'] === 'df_runs' && $r['idempotency_key'] === 'df_run:run_abc' && ! isset($r['strict']));
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/check'));
        $this->assertSame('pending', $pending);
    }

    public function test_run_commit_waits_for_transaction_and_skips_on_rollback(): void
    {
        $this->fake(2, 30);
        $conn = (new \App\Models\DfFlow)->getConnectionName() ?? (string) config('database.default');
        config(['database.default' => $conn]);
        try {
            DB::transaction(function (): void {
                $status = 'pending';
                DataFactoryQuota::consumeRun(7, 9, 'run_rolled_back', $status, 3);
                Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/commit'));
                throw new \RuntimeException('conflict');
            });
        } catch (\RuntimeException) {
        }
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/commit'));

        DB::transaction(function (): void {
            $status = 'pending';
            DataFactoryQuota::consumeRun(7, 9, 'run_committed', $status, 3);
            Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/commit'));
        });
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/commit') && $r['idempotency_key'] === 'df_run:run_committed');
    }

    public function test_run_over_quota_passes_402(): void
    {
        $this->fake(2, 30, 402, 200, 100);
        try {
            $running = 'running';
            DataFactoryQuota::consumeRun(7, 9, 'run_x', $running, 3);
            $this->fail('expected BillingDenied');
        } catch (BillingDenied $e) {
            $this->assertSame(402, $e->status);
            $this->assertSame('QUOTA_EXCEEDED', $e->body['code']);
        }
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/commit'));
    }

    public function test_scheduled_callback_over_quota_records_failed_run_instead_of_throwing(): void
    {
        $this->fake(2, 30, 402, 200, 100);
        $status = 'pending';
        DataFactoryQuota::consumeRun(7, 9, 'run_sched', $status, null);
        $this->assertSame('failed', $status);
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/commit'));
    }

    public function test_run_when_billing_down_is_allowed_and_queued(): void
    {
        Http::fake(fn () => throw new ConnectionException('down'));
        $running = 'running';
        DataFactoryQuota::consumeRun(7, 9, 'run_y', $running, 3);
        $this->assertStringContainsString('df_run:run_y', (string) file_get_contents(PendingUsage::path()));
    }

    public function test_schedule_interval_reverse_cap(): void
    {
        $this->fake(2, 30);
        DataFactoryQuota::assertScheduleInterval(7, true, 'hourly', '');
        DataFactoryQuota::assertScheduleInterval(7, false, 'every_5m', ''); // 不启用不查
        DataFactoryQuota::assertScheduleInterval(7, true, 'custom', '0 */2 * * *');
        Http::assertNotSent(fn (Request $r) => str_ends_with($r->url(), '/check'));

        $this->expectException(BillingDenied::class);
        DataFactoryQuota::assertScheduleInterval(7, true, 'every_10m', '');
    }

    public function test_interval_estimates(): void
    {
        $this->assertSame(5, DataFactoryQuota::intervalMinutes('every_5m', ''));
        $this->assertSame(1440, DataFactoryQuota::intervalMinutes('daily_1', ''));
        $this->assertSame(1, DataFactoryQuota::intervalMinutes('custom', '* * * * *'));
        $this->assertSame(15, DataFactoryQuota::intervalMinutes('custom', '*/15 * * * *'));
        $this->assertSame(15, DataFactoryQuota::intervalMinutes('custom', '0,15,30,45 * * * *'));
        $this->assertSame(60, DataFactoryQuota::intervalMinutes('custom', '5 * * * *'));
        $this->assertSame(180, DataFactoryQuota::intervalMinutes('custom', '0 */3 * * *'));
        $this->assertSame(1440, DataFactoryQuota::intervalMinutes('custom', '30 2 * * *'));
        $this->assertNull(DataFactoryQuota::intervalMinutes('custom', 'bad'));
    }
}
