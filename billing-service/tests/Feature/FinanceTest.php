<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 充值（对公转账 / 未开通的在线渠道）、转账审核、双人调账 / 入账 / 退款、审计、支付回调 */
class FinanceTest extends TestCase
{
    public function test_bank_transfer_recharge_receipt_and_approve(): void
    {
        config(['billing.channels.BANK_TRANSFER.payee_name' => '测试收款户', 'billing.channels.BANK_TRANSFER.payee_account' => '000111']);
        $r = $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 50000, 'channel' => 'BANK_TRANSFER'], $this->gw(5))->assertOk()
            ->assertJsonPath('data.payee.account_name', '测试收款户')->assertJsonPath('data.payee.configured', true);
        $no = $r->json('data.recharge_no');
        $this->postJson("/api/v1/billing/recharges/{$no}/receipt", ['file_id' => 123, 'url' => 'https://oss.example/x.png'], $this->gw(5))->assertOk()
            ->assertJsonPath('data.status', 'REVIEWING');
        $this->getJson('/api/v1/billing/admin/transfers', $this->admin())->assertOk()
            ->assertJsonPath('data.items.0.recharge_no', $no)->assertJsonPath('data.items.0.status', 'PENDING_REVIEW')
            ->assertJsonPath('data.items.0.receipt_url', 'https://oss.example/x.png');
        $this->postJson("/api/v1/billing/admin/transfers/{$no}/reject", [], $this->admin())->assertStatus(422);
        $this->postJson("/api/v1/billing/admin/transfers/{$no}/approve", ['remark' => 'ok'], $this->admin())->assertOk()->assertJsonPath('data.status', 'APPROVED');
        // 重复审核不重复入账
        $this->postJson("/api/v1/billing/admin/transfers/{$no}/approve", [], $this->admin());
        $this->assertSame(50000, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.transfer.approve']);
        $this->getJson('/api/v1/billing/recharges', $this->gw(5))->assertOk()->assertJsonPath('data.items.0.status', 'SUCCESS');
    }

    /** 走查-付款商店：流水有每笔之后的余额、没有英文代码；平台转账列表带付款单号，能和客户的附言核对 */
    public function test_transactions_have_running_balance_and_chinese_titles(): void
    {
        $w = app(\App\Billing\WalletService::class);
        foreach ([['RECHARGE', 'COMPANY_CASH', 'C', 1000], ['ADJUST', 'COMPANY_GIFT', 'C', 300], ['MARKET_PAY', 'COMPANY_CASH', 'D', 400], ['MARKET_REFUND', 'COMPANY_CASH', 'C', 150]] as $i => [$biz, $acc, $dir, $cents]) {
            $w->post(5, $biz, 'B'.$i, 'k'.$i, [
                [$acc, $dir, $cents],
                [\App\Billing\Support\Accounts::REVENUE, $dir === 'C' ? 'D' : 'C', $cents],
            ]);
        }
        $all = $this->getJson('/api/v1/billing/wallet/transactions', $this->gw(5))->assertOk()->json('data.items');
        $this->assertSame([750, 600, 300, 1000], array_column($all, 'balance_after_cents'));
        $this->assertSame(['应用市场退款', '应用市场支付', '平台调账', '充值入账'], array_column($all, 'title'));
        // 翻页、按账户看，数字不变
        $this->assertSame([300, 1000], array_column($this->getJson('/api/v1/billing/wallet/transactions?limit=2&page=2', $this->gw(5))->json('data.items'), 'balance_after_cents'));
        $this->assertSame([750, 600, 1000], array_column($this->getJson('/api/v1/billing/wallet/transactions?account=CASH', $this->gw(5))->json('data.items'), 'balance_after_cents'));

        $no = $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 100, 'channel' => 'BANK_TRANSFER'], $this->gw(5))->assertOk()->json('data.pay_no');
        $this->postJson('/api/v1/billing/recharges/'.DB::table('recharges')->value('recharge_no').'/receipt', ['file_id' => 9], $this->gw(5))->assertOk();
        $this->getJson('/api/v1/billing/admin/transfers', $this->admin())->assertOk()->assertJsonPath('data.items.0.pay_no', $no);
        $this->assertNotEmpty($no);
    }

    public function test_online_channels_not_enabled(): void
    {
        $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 100, 'channel' => 'WECHAT_PAY'], $this->gw(5))
            ->assertStatus(400)->assertJsonPath('code', 'CHANNEL_NOT_ENABLED')->assertJsonPath('data.channel', 'WECHAT_PAY');
        $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 100, 'channel' => 'ALIPAY'], $this->gw(5))->assertStatus(400);
    }

    public function test_pay_notify_logs_and_rejects(): void
    {
        $this->postJson('/api/v1/pay/notify/WECHAT_PAY', ['x' => 1])->assertStatus(403);
        $this->postJson('/api/v1/pay/notify/WECHAT_PAY', ['x' => 1], ['X-Billing-Gateway-Token' => 'test-gateway-token', 'Cookie' => 'sid=1'])
            ->assertStatus(400)->assertJsonPath('code', 'CHANNEL_NOT_ENABLED');
        $log = DB::table('callback_logs')->first();
        $this->assertSame('CHANNEL_NOT_ENABLED', $log->result);
        $this->assertStringNotContainsString('test-gateway-token', (string) $log->headers);
        $this->assertStringNotContainsString('sid=1', (string) $log->headers);
    }

    public function test_adjustment_two_person(): void
    {
        $a = $this->postJson('/api/v1/billing/admin/wallet-adjustments', ['company_id' => 5, 'account' => 'GIFT', 'amount_cents' => 3000, 'reason' => '补偿'], $this->admin(900))
            ->assertOk()->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.initiator_id', 900);
        $id = $a->json('data.id');
        $this->postJson("/api/v1/billing/admin/wallet-adjustments/{$id}/approve", [], $this->admin(900))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('gift_cents'));
        $this->postJson("/api/v1/billing/admin/wallet-adjustments/{$id}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->assertSame(3000, (int) DB::table('wallets')->where('company_id', 5)->value('gift_cents'));
        // 扣成负数不行
        $b = $this->postJson('/api/v1/billing/admin/wallet-adjustments', ['company_id' => 5, 'account' => 'CASH', 'amount_cents' => -1, 'reason' => '误'], $this->admin(900))->assertOk();
        $this->postJson('/api/v1/billing/admin/wallet-adjustments/'.$b->json('data.id').'/approve', [], $this->admin(901))->assertStatus(402)->assertJsonPath('code', 'INSUFFICIENT_BALANCE');
        $this->getJson('/api/v1/billing/admin/wallet-adjustments', $this->admin())->assertOk()->assertJsonPath('data.total', 2);
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'admin.adjustment.request')->count());
    }

    public function test_admin_credit_two_person_and_reject(): void
    {
        $id = $this->postJson('/api/v1/billing/admin/credits', ['company_id' => 5, 'amount_cents' => 8000, 'reason' => '线下收款', 'voucher' => 'V1'], $this->admin(900))->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/credits/{$id}/approve", [], $this->admin(900))->assertStatus(403);
        $this->postJson("/api/v1/billing/admin/credits/{$id}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame(8000, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->assertSame(1, DB::table('payments')->where('company_id', 5)->where('channel', 'ADMIN_CREDIT')->where('status', 'PAID')->count());

        $id2 = $this->postJson('/api/v1/billing/admin/credits', ['company_id' => 5, 'amount_cents' => 1, 'reason' => 'x'], $this->admin(900))->json('data.id');
        $this->postJson("/api/v1/billing/admin/credits/{$id2}/reject", ['reason' => '不对'], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->getJson('/api/v1/billing/admin/credits', $this->admin())->assertOk()->assertJsonPath('data.total', 2);
    }

    public function test_refund_freezes_cash_and_needs_second_person(): void
    {
        $this->fund(5, 10000, 500);
        $id = $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 4000, 'reason' => '退余额'], $this->admin(900))->assertOk()->json('data.id');
        $w = DB::table('wallets')->where('company_id', 5)->first();
        $this->assertSame(6000, (int) $w->cash_cents);
        $this->assertSame(4000, (int) $w->frozen_cents);
        $this->postJson("/api/v1/billing/admin/refunds/{$id}/approve", [], $this->admin(900))->assertStatus(403);
        $this->postJson("/api/v1/billing/admin/refunds/{$id}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('frozen_cents'));
        // 赠送金不能退：累计充值现金 10000 − 已退 4000 = 最多再退 6000
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 6001, 'reason' => 'x'], $this->admin(900))
            ->assertStatus(409)->assertJsonPath('code', 'REFUND_EXCEEDS_PAID')->assertJsonPath('data.refundable_cents', 6000);
        // 驳回解冻
        $id2 = $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 1000, 'reason' => 'x'], $this->admin(900))->json('data.id');
        $this->postJson("/api/v1/billing/admin/refunds/{$id2}/reject", ['reason' => 'no'], $this->admin(901))->assertOk();
        $this->assertSame(6000, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
    }

    public function test_enterprise_wallet_transactions(): void
    {
        $this->fund(5, 1234);
        $this->getJson('/api/v1/billing/wallet', $this->gw(5))->assertOk()->assertJsonPath('data.cash_cents', 1234);
        $this->getJson('/api/v1/billing/wallet/transactions', $this->gw(5))->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/v1/billing/wallet', $this->gw(5, 11, 'member'))->assertStatus(403)->assertJsonPath('code', 'FINANCE_FORBIDDEN');
    }
}
