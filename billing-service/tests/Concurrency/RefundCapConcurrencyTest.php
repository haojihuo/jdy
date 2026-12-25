<?php

namespace Tests\Concurrency;

use App\Billing\FinanceService;
use App\Billing\Support\BillingException;
use App\Billing\WalletService;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/**
 * 退款合计不超过企业实付（S13-4）的真并发：多进程 + MySQL 行锁。默认跳过；在一次性库上手工跑，跑法见 MysqlConcurrencyTest。
 * 会 migrate:fresh 清空所连的库，只能连一次性测试库（库名必须带 test）。
 */
class RefundCapConcurrencyTest extends BaseTestCase
{
    private int $cid = 5;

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
        config(['billing.refund_reason_required' => false]);
        $this->newCompany(5);
    }

    /** 换一家企业：实付 100 元（充值 RC-A 60 元 + RC-B 40 元），平台另送 200 元到余额 */
    private function newCompany(int $cid): void
    {
        $this->cid = $cid;
        $w = app(WalletService::class);
        foreach (["RC-A{$cid}" => 6000, "RC-B{$cid}" => 4000] as $no => $amt) {
            DB::table('recharges')->insert(['recharge_no' => $no, 'company_id' => $cid, 'amount_cents' => $amt, 'channel' => 'BANK_TRANSFER', 'status' => 'PAID', 'created_at' => now(), 'updated_at' => now()]);
            DB::transaction(fn () => $w->post($cid, 'RECHARGE', $no, 'recharge:'.$no, [['CHANNEL_IN_TRANSIT', 'D', $amt], ['COMPANY_CASH', 'C', $amt]]));
        }
        DB::transaction(fn () => $w->post($cid, 'ADJUST', 'T', 'gift-cash-'.$cid, [['ADJUSTMENT', 'D', 20000], ['COMPANY_CASH', 'C', 20000]]));
    }

    /** 几个进程等到同一刻再一起动手 @param list<callable():void> $works */
    private function together(array $works): void
    {
        DB::disconnect();
        $at = microtime(true) + 1.0;
        $pids = [];
        foreach ($works as $i => $work) {
            $pid = pcntl_fork();
            if ($pid === 0) {
                DB::reconnect();
                DB::select('select 1');
                usleep((int) max(0, ($at - microtime(true)) * 1e6));
                try {
                    $work();
                } catch (BillingException) {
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

    private function sum(array $status): int
    {
        return (int) DB::table('refunds')->where('company_id', $this->cid)->whereIn('status', $status)->sum('amount_cents');
    }

    /** 余额少掉的正好是退款合计，没批的都冻着 */
    private function assertBooksOk(): void
    {
        $out = $this->sum(['PENDING', 'PROCESSING', 'APPROVED']);
        $w = DB::table('wallets')->where('company_id', $this->cid)->first();
        $this->assertSame([30000 - $out, $this->sum(['PENDING', 'PROCESSING'])], [(int) $w->cash_cents, (int) $w->frozen_cents]);
    }

    /** 同时提交两笔，各自都没超，合起来超了：只收得下一笔 */
    public function test_two_requests_at_the_same_moment(): void
    {
        $f = app(FinanceService::class);
        for ($round = 0; $round < 5; $round++) {
            $this->newCompany(6 + $round);
            $this->together([
                fn () => $f->requestRefund($this->cid, 10000, '退款', null, 900),
                fn () => $f->requestRefund($this->cid, 6000, '退款', 'RC-A'.$this->cid, 902),
            ]);
            $this->assertSame(1, DB::table('refunds')->where('company_id', $this->cid)->count(), "第 {$round} 轮");
            $this->assertBooksOk();
        }
    }

    /** 十二个人一起按各种填法退 25 元：合起来不超过实付 100 元，也不会少收 */
    public function test_many_requests_fill_up_to_the_total(): void
    {
        $f = app(FinanceService::class);
        $works = [];
        for ($i = 0; $i < 12; $i++) {
            $works[] = fn () => $f->requestRefund($this->cid, 2500, '退款', [null, null, 'RC-A'.$this->cid, 'RC-B'.$this->cid][$i % 4], 900 + $i);
        }
        $this->together($works);
        $this->assertSame(10000, $this->sum(['PENDING'])); // 不写单号的有 6 笔，足够补满
        $this->assertBooksOk();
    }

    /** 旧程序留下两笔、合起来超了：两位财务同时批，不会都批过；驳回一笔后，另一笔批得过，钱只出一次 */
    public function test_two_approvals_at_the_same_moment(): void
    {
        $f = app(FinanceService::class);
        $one = (int) $f->requestRefund($this->cid, 10000, '退款', null, 900)['id'];
        DB::table('refunds')->where('id', $one)->update(['status' => 'REJECTED']);
        $two = (int) $f->requestRefund($this->cid, 6000, '退款', 'RC-A'.$this->cid, 900)['id'];
        DB::table('refunds')->where('id', $one)->update(['status' => 'PENDING']);
        $this->together([fn () => $f->reviewRefund($one, true, 901, null), fn () => $f->reviewRefund($two, true, 902, null)]);
        $this->assertSame(0, $this->sum(['APPROVED']));
        $f->reviewRefund($two, false, 901, '重复');
        $this->together(array_map(fn (int $who) => fn () => $f->reviewRefund($one, true, $who, null), [901, 902, 903, 904]));
        $this->assertSame([10000, 1], [$this->sum(['APPROVED']), DB::table('wallet_txns')->where('biz_type', 'REFUND')->count()]);
        $this->assertBooksOk();
    }
}
