<?php

namespace Tests\Feature;

use App\Billing\Support\BillingException;
use App\Billing\WalletService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 钱包加锁与记账：SELECT … FOR UPDATE、不能扣成负数、同键只记一次、借贷平衡。
 * sqlite 不支持行锁，这里验证锁语句确实带了 FOR UPDATE；真并发在 MySQL 上验证（见 A.md）。
 */
class WalletLockTest extends TestCase
{
    public function test_wallet_query_uses_for_update(): void
    {
        $q = app(WalletService::class)->lockedQuery(5);
        $this->assertTrue($q->lock === true);
    }

    public function test_lock_requires_transaction(): void
    {
        // RefreshDatabase 把每个测试包在事务里，这里先退到 0 层再验证
        $level = DB::transactionLevel();
        DB::rollBack(0);
        try {
            app(WalletService::class)->lock(5);
            $this->fail('lock outside a transaction should throw');
        } catch (\InvalidArgumentException) {
            $this->assertTrue(true);
        } finally {
            for ($i = 0; $i < $level; $i++) {
                DB::beginTransaction();
            }
        }
    }

    public function test_no_overspend_and_idempotent_post(): void
    {
        $this->fund(5, 1000);
        $w = app(WalletService::class);
        $legs = [['COMPANY_CASH', 'D', 600], ['PLATFORM_REVENUE', 'C', 600]];
        DB::transaction(fn () => $w->post(5, 'ORDER_PAY', 'O1', 'k1', $legs));
        DB::transaction(fn () => $w->post(5, 'ORDER_PAY', 'O1', 'k1', $legs));
        $this->assertSame(400, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        try {
            DB::transaction(fn () => $w->post(5, 'ORDER_PAY', 'O2', 'k2', $legs));
            $this->fail('should not overspend');
        } catch (BillingException $e) {
            $this->assertSame('INSUFFICIENT_BALANCE', $e->errorCode);
        }
        $this->assertSame(400, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        // 每笔借贷平衡
        foreach (DB::table('wallet_entries')->get()->groupBy('txn_no') as $entries) {
            $d = $entries->where('direction', 'D')->sum('amount_cents');
            $c = $entries->where('direction', 'C')->sum('amount_cents');
            $this->assertSame((int) $d, (int) $c);
        }
    }

    public function test_unbalanced_legs_rejected(): void
    {
        $this->expectException(\Throwable::class);
        DB::transaction(fn () => app(WalletService::class)->post(5, 'X', null, 'bad', [['COMPANY_CASH', 'C', 5], ['ADJUSTMENT', 'D', 4]]));
    }
}
