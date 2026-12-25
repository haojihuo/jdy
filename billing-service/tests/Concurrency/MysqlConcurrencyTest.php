<?php

namespace Tests\Concurrency;

use App\Billing\Support\BillingException;
use App\Billing\UsageService;
use App\Billing\WalletService;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * 真并发（多进程 + MySQL 行锁）。默认跳过；在一次性库上手工跑：
 *   DB_CONNECTION=mysql DB_DATABASE=jdy2_billing_test_a DB_USERNAME=... DB_SOCKET=... \
 *   BILLING_TEST_MYSQL=1 php vendor/bin/phpunit tests/Concurrency
 * 注意：会 migrate:fresh 清空所连的库，只能连一次性测试库。
 */
class MysqlConcurrencyTest extends BaseTestCase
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
                    posix_kill(getmypid(), SIGKILL);
                }
                posix_kill(getmypid(), SIGKILL); // 直接退出，不跑父进程的析构 / 关库
            }
            $pids[] = $pid;
        }
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status);
        }
        DB::reconnect();
    }

    public function test_concurrent_wallet_spend_never_overdraws(): void
    {
        $w = app(WalletService::class);
        DB::transaction(fn () => $w->post(5, 'RECHARGE', 'T', 'fund', [['CHANNEL_IN_TRANSIT', 'D', 2000], ['COMPANY_CASH', 'C', 2000]]));
        $this->fork(function (int $i) use ($w): void {
            for ($n = 0; $n < 5; $n++) {
                try {
                    DB::transaction(fn () => $w->post(5, 'ORDER_PAY', 'O', "pay-{$i}-{$n}", [['COMPANY_CASH', 'D', 100], ['PLATFORM_REVENUE', 'C', 100]]));
                } catch (BillingException) {
                }
                // 同一个幂等键再来一次：不重复扣
                try {
                    DB::transaction(fn () => $w->post(5, 'ORDER_PAY', 'O', "pay-{$i}-{$n}", [['COMPANY_CASH', 'D', 100], ['PLATFORM_REVENUE', 'C', 100]]));
                } catch (BillingException) {
                }
            }
        });
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->assertSame(20, DB::table('wallet_txns')->where('biz_type', 'ORDER_PAY')->count());
        // 缓存余额和分录一致（这里的 ORDER_PAY 是直接记账、没有订单，所以忽略 orders_vs_revenue）
        $issues = array_filter(app(\App\Billing\Reconciler::class)->checkCompany(5), fn ($x) => $x['check'] !== 'orders_vs_revenue');
        $this->assertSame([], array_values($issues));
    }

    public function test_concurrent_strict_commits_respect_quota_and_idempotency(): void
    {
        $u = app(UsageService::class);
        $u->commit(5, ['meter' => 'ai_points', 'qty' => 0, 'idempotency_key' => 'warm'], 't');
        $this->fork(function (int $i) use ($u): void {
            for ($n = 0; $n < 10; $n++) {
                foreach ([1, 2] as $_) { // 每个键发两次
                    try {
                        $u->commit(5, ['meter' => 'ai_points', 'qty' => 10, 'idempotency_key' => "c-{$i}-{$n}", 'strict' => true], 't');
                    } catch (BillingException) {
                    }
                }
            }
        });
        // FREE ai_points = 200：恰好 20 笔成功
        $m = DB::table('usage_monthly')->where('company_id', 5)->where('meter_key', 'ai_points')->first();
        $this->assertSame(200, (int) $m->used);
        $this->assertSame(200, (int) DB::table('usage_ledger')->where('company_id', 5)->sum('qty'));
        $this->assertSame(21, DB::table('usage_ledger')->where('company_id', 5)->count());
    }

    public function test_concurrency_slots_under_contention(): void
    {
        $u = app(UsageService::class);
        $this->fork(function (int $i) use ($u): void {
            try {
                $u->acquire(5, 'ai_concurrent_runs', "slot-{$i}", 60);
            } catch (BillingException) {
            }
        });
        // FREE 的 AI 并发 = 1
        $this->assertSame(1, DB::table('concurrency_slots')->where('company_id', 5)->count());
    }

    /**
     * 合作伙伴体系（product/13 §5 末）：违约冻结和余额扣款 / 保证金扣罚同时发生，任何桶都不出负数、账平。
     * 锁顺序都是 订单 → 主钱包 → 类型化钱包，所以不会死锁。
     */
    public function test_concurrent_penalty_freeze_and_spend_never_negative(): void
    {
        $this->seed(\Database\Seeders\PartnerBillingSeeder::class);
        $w = app(WalletService::class);
        DB::transaction(fn () => $w->post(5, 'RECHARGE', 'T', 'fund', [['CHANNEL_IN_TRANSIT', 'D', 50000], ['COMPANY_CASH', 'C', 50000]]));
        DB::transaction(fn () => $w->post(5, 'ADJUST', 'T', 'dep', [['ADJUSTMENT', 'D', 50000], ['TYPED_AVAILABLE', 'C', 50000, 'DEPOSIT']]));
        $this->fork(function (int $i) use ($w): void {
            for ($n = 0; $n < 4; $n++) {
                try {
                    if ($i % 2 === 0) {
                        app(\App\Billing\Partner\PenaltyService::class)->create([
                            'company_id' => 5, 'amount_cents' => 7000, 'idempotency_key' => "pen-{$i}-{$n}", 'reason' => 'x',
                            'operator_id' => 1, 'approver_id' => 2,
                        ], 'test');
                    } elseif ($i % 4 === 1) {
                        DB::transaction(fn () => $w->post(5, 'ORDER_PAY', 'O', "pay-{$i}-{$n}", [['COMPANY_CASH', 'D', 3000], ['PLATFORM_REVENUE', 'C', 3000]]));
                    } else {
                        app(\App\Billing\Partner\TypedWalletService::class)->op('deduct', [
                            'company_id' => 5, 'wallet_code' => 'DEPOSIT', 'amount_cents' => 3000, 'from' => 'available', 'idempotency_key' => "ded-{$i}-{$n}",
                            'operator_id' => 1, 'approver_id' => 2, 'reason' => 'x',
                        ], 'test');
                    }
                } catch (BillingException) {
                }
            }
        });
        $wallet = DB::table('wallets')->where('company_id', 5)->first();
        $typed = DB::table('typed_wallets')->where('company_id', 5)->where('wallet_code', 'DEPOSIT')->first();
        foreach (['cash_cents', 'gift_cents', 'frozen_cents'] as $c) {
            $this->assertGreaterThanOrEqual(0, (int) $wallet->{$c}, $c);
        }
        foreach (['available_cents', 'gift_cents', 'frozen_cents'] as $c) {
            $this->assertGreaterThanOrEqual(0, (int) $typed->{$c}, $c);
        }
        // 每张违约单：冻结现金 + 冻结保证金 + 待缴 = 金额
        $pens = DB::table('penalties')->where('company_id', 5)->get();
        $this->assertSame(16, $pens->count());
        foreach ($pens as $p) {
            $this->assertSame(7000, (int) $p->frozen_cash_cents + (int) $p->frozen_typed_cents + (int) $p->arrears_cents);
        }
        $this->assertSame((int) $wallet->frozen_cents, (int) $pens->sum('frozen_cash_cents'));
        $issues = array_filter(app(\App\Billing\Reconciler::class)->checkCompany(5), fn ($x) => $x['check'] !== 'orders_vs_revenue');
        $this->assertSame([], array_values($issues));
    }
}
