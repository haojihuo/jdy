<?php

namespace Tests\Concurrency;

use App\Billing\Market\MarketOrderService;
use App\Billing\Market\MarketRefundService;
use App\Billing\Market\SettlementService;
use App\Billing\OrderService;
use App\Billing\Reconciler;
use App\Billing\WalletService;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * 应用市场的真并发（多进程 + MySQL 行锁，product/15 MH1 / MH3 / MH6）。默认跳过；在一次性库上手工跑：
 *   DB_CONNECTION=mysql DB_DATABASE=jdy2_tmp_mkt_mh_test ... BILLING_TEST_MYSQL=1 php vendor/bin/phpunit tests/Concurrency
 * 会 migrate:fresh 清空所连的库，只能连一次性测试库（库名必须带 test）。
 */
class MarketConcurrencyTest extends BaseTestCase
{
    private const WORKERS = 8;

    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('BILLING_TEST_MYSQL') !== '1' || DB::getDriverName() !== 'mysql' || ! function_exists('pcntl_fork')) {
            $this->markTestSkipped('需要 BILLING_TEST_MYSQL=1、MySQL 和 pcntl');
        }
        if (! str_contains((string) DB::getDatabaseName(), 'test')) {
            $this->markTestSkipped('库名里必须带 test，防止误清正式库');
        }
        Artisan::call('migrate:fresh', ['--force' => true]);
        $this->seed(CatalogSeeder::class);
    }

    /** @param callable(int):void $work */
    private function fork(callable $work): void
    {
        DB::disconnect();
        $pids = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::reconnect();
                try {
                    $work($i);
                } catch (\Throwable $e) {
                    fwrite(STDERR, 'worker '.$i.': '.$e->getMessage()."\n");
                }
                posix_kill(getmypid(), SIGKILL);
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::reconnect();
    }

    private function order(int $cid, string $mno, int $amount = 10000): object
    {
        return app(MarketOrderService::class)->create(['company_id' => $cid, 'market_order_no' => $mno, 'amount_cents' => $amount, 'lines' => [
            ['line_no' => 1, 'alloc_cents' => 3000],
            ['line_no' => 2, 'alloc_cents' => $amount - 3000, 'owner_partner_id' => 501, 'partner_company_id' => 7, 'commission_bp' => 2000],
        ]]);
    }

    private function fund(int $cid, int $cash): void
    {
        $w = app(WalletService::class);
        DB::transaction(fn () => $w->post($cid, 'RECHARGE', 'T', 'fund-'.$cid.'-'.uniqid(), [['CHANNEL_IN_TRANSIT', 'D', $cash], ['COMPANY_CASH', 'C', $cash]]));
    }

    public function test_concurrent_pay_and_refund_never_double_spend_or_over_refund(): void
    {
        $this->fund(5, 15000);
        $o = $this->order(5, 'MC-1');
        // 8 个进程同时付同一张单：只扣一次
        $this->fork(function () use ($o): void {
            try {
                app(OrderService::class)->pay(5, $o->order_no, false, 1);
            } catch (\Throwable) {
            }
        });
        $this->assertSame('PAID', DB::table('orders')->where('order_no', $o->order_no)->value('status'));
        $this->assertSame(1, DB::table('wallet_txns')->where('biz_type', 'MARKET_PAY')->count());
        $this->assertSame(5000, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));

        // 8 个进程各退 2000（不同幂等键，market 侧已双人）：合计不超过 10000
        $this->fork(function (int $i) use ($o): void {
            try {
                app(MarketRefundService::class)->request($o->order_no, ['idempotency_key' => 'cr-'.$i, 'amount_cents' => 2000, 'reason' => 'x', 'operator_id' => 61, 'approver_id' => 62]);
            } catch (\Throwable) {
            }
        });
        $this->assertSame(5, DB::table('market_refunds')->where('status', 'REFUNDED')->count());
        $this->assertSame(10000, (int) DB::table('market_refunds')->where('status', 'REFUNDED')->sum('amount_cents'));
        $this->assertSame(15000, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));

        // 同一个幂等键并发：只有一笔
        $o2 = $this->order(5, 'MC-2', 5000);
        app(OrderService::class)->pay(5, $o2->order_no, false, 1);
        $this->fork(function () use ($o2): void {
            try {
                app(MarketRefundService::class)->request($o2->order_no, ['idempotency_key' => 'same', 'amount_cents' => 1000, 'reason' => 'x', 'operator_id' => 61, 'approver_id' => 62]);
            } catch (\Throwable) {
            }
        });
        $this->assertSame(1, DB::table('market_refunds')->where('idempotency_key', 'same')->count());
        $this->assertSame(1, DB::table('wallet_txns')->where('biz_type', 'MARKET_REFUND')->where('biz_no', DB::table('market_refunds')->where('idempotency_key', 'same')->value('refund_no'))->count());
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
    }

    public function test_concurrent_settlement_ingest_never_exceeds_line_basis(): void
    {
        $this->fund(5, 10000);
        $o = $this->order(5, 'MC-3');
        app(OrderService::class)->pay(5, $o->order_no, false, 1);
        // 行结算基数 7000；8 个进程各写 1000（不同里程碑）：最多 7 条
        $this->fork(function (int $i) use ($o): void {
            try {
                app(SettlementService::class)->ingest([['order_no' => $o->order_no, 'line_no' => 2, 'partner_subject_id' => 501, 'basis_cents' => 1000,
                    'milestone_no' => $i + 1, 'commission_bp' => 2000, 'settle_due_at' => now()->toIso8601String()]]);
            } catch (\Throwable) {
            }
        });
        $this->assertSame(7, DB::table('partner_settlement_items')->count());
        $this->assertSame(7000, (int) DB::table('partner_settlement_items')->sum('basis_cents'));
        // 并发冲回：合计不超过已结
        $this->fork(function (int $i) use ($o): void {
            try {
                app(SettlementService::class)->reverse(['order_no' => $o->order_no, 'line_no' => 2, 'basis_cents' => 1500, 'idempotency_key' => 'rv-'.$i]);
            } catch (\Throwable) {
            }
        });
        $this->assertSame(4, DB::table('settlement_reversals')->count());
        $this->assertSame(1000, (int) DB::table('partner_settlement_items')->where('status', '<>', 'VOID')->sum('basis_cents'));
        $this->assertSame([], app(Reconciler::class)->checkSettlement());
    }
}
