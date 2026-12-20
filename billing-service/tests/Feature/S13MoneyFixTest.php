<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use App\Billing\Support\Limits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** S13-3 / S13-4 / S13-5 / S13-6 和低危（金额、期限、链接） */
class S13MoneyFixTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-10-01 10:00:00', 'Asia/Shanghai'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function buy(int $cid, string $type, string $sku, int $qty = 1, bool $gift = true): string
    {
        $q = $this->postJson('/api/v1/billing/quote', ['type' => $type, 'sku_code' => $sku, 'qty' => $qty], $this->gw($cid))->assertOk()->json('data.quote_id');
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q], $this->gw($cid))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => $gift], $this->gw($cid))->assertOk()->assertJsonPath('data.status', 'PAID');

        return $no;
    }

    private function ask(int $cid, int $amount, array $x = [])
    {
        return $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => $cid, 'amount_cents' => $amount, 'reason' => '退款'] + $x, $this->admin(900));
    }

    private function ok(int $id)
    {
        return $this->postJson("/api/v1/billing/admin/refunds/{$id}/approve", [], $this->admin(901));
    }

    private function refund(int $cid, int $amount, array $x = []): array
    {
        $id = $this->ask($cid, $amount, $x)->assertOk()->json('data.id');

        return $this->ok($id)->assertOk()->json('data');
    }

    private function adjust(int $cid, int $amount): void
    {
        $id = $this->postJson('/api/v1/billing/admin/wallet-adjustments', ['company_id' => $cid, 'account' => 'CASH', 'amount_cents' => $amount, 'reason' => 'x'], $this->admin(900))->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/wallet-adjustments/{$id}/approve", [], $this->admin(901))->assertOk();
    }

    private function cash(int $cid): int
    {
        return (int) DB::table('wallets')->where('company_id', $cid)->value('cash_cents');
    }

    private function sub(int $cid): object
    {
        return DB::table('subscriptions')->where('company_id', $cid)->first();
    }

    private function balanced(int $cid): void
    {
        $this->assertSame([], app(Reconciler::class)->checkCompany($cid));
    }

    private function st(string $no): array
    {
        $o = DB::table('orders')->where('order_no', $no)->first();

        return [$o->status, (int) $o->refunded_cents];
    }

    // ---------------- S13-4 ----------------

    public function test_refund_scopes_cannot_stack_beyond_real_payments(): void
    {
        $c = $this->postJson('/api/v1/billing/admin/credits', ['company_id' => 5, 'amount_cents' => 10000, 'reason' => '线下收款'], $this->admin(900))->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/credits/{$c}/approve", [], $this->admin(901))->assertOk();
        $src = DB::table('wallet_adjustments')->where('company_id', 5)->value('adj_no');
        $this->adjust(5, 10000); // 平台补偿 100 元：客户没付过
        $this->refund(5, 10000);
        $this->ask(5, 10000, ['recharge_no' => $src])->assertStatus(409)->assertJsonPath('code', 'REFUND_EXCEEDS_PAID')->assertJsonPath('data.refundable_cents', 0);
        $this->ask(5, 1, ['recharge_no' => $src])->assertStatus(409);
        $this->ask(5, 1)->assertStatus(409);
        $this->assertSame(10000, (int) DB::table('refunds')->whereIn('status', ['PENDING', 'APPROVED'])->sum('amount_cents'));
        $this->balanced(5);
    }

    public function test_platform_decrease_lowers_what_can_be_paid_out(): void
    {
        $this->fund(5, 10000);
        $id = $this->ask(5, 10000)->assertOk()->json('data.id'); // 在等审核
        $this->postJson("/api/v1/billing/admin/refunds/{$id}/reject", ['reason' => 'x'], $this->admin(901))->assertOk();
        $this->adjust(5, -4000);  // 动了客户付的钱
        $this->adjust(5, 2000);
        $this->ask(5, 8001)->assertStatus(409)->assertJsonPath('data.refundable_cents', 8000);
        $this->ask(5, 8000)->assertOk();
    }

    // ---------------- S13-5 ----------------

    public function test_order_refund_returns_money_to_balance_and_revokes_plan_and_pack(): void
    {
        $this->fund(5, 600000);
        $new = $this->buy(5, 'NEW', 'BASIC_YEAR');
        $pack = $this->buy(5, 'PACK', 'PACK_AI_50K');
        $left = $this->cash(5);
        $paidNew = (int) DB::table('orders')->where('order_no', $new)->value('paid_cash_cents');
        $this->assertSame(0, 600000 - $left - $paidNew - 169900);

        $r = $this->refund(5, 169900, ['order_no' => $pack]);
        $this->assertSame($left + 169900, $this->cash(5));
        $this->assertSame(['ORDER', 'REVOKE', 'APPROVED'], [$r['kind'], $r['entitlement_action'], $r['status']]);
        $this->assertSame(['REFUNDED', 169900], $this->st($pack));
        $this->assertSame(0, app(\App\Billing\EntitlementService::class)->packRemaining(5, 'ai_points'));

        $this->refund(5, $paidNew, ['order_no' => $new]);
        $this->assertSame(600000, $this->cash(5));
        $this->assertSame(['FREE', null], [$this->sub(5)->edition_code, $this->sub(5)->expires_at]);
        $this->assertSame(['REFUNDED', $paidNew], $this->st($new));
        $this->assertSame(0, DB::table('subscription_periods')->where('company_id', 5)->whereNull('voided_at')->count());
        $this->ask(5, 1, ['order_no' => $new])->assertStatus(409)->assertJsonPath('code', 'ORDER_REFUNDED');
        $this->balanced(5);
        // 余额再打回银行走原路退款，总数不超过真正付进来的
        $this->refund(5, 600000);
        $this->ask(5, 1)->assertStatus(409);
        $this->assertSame(0, $this->cash(5));
        $this->balanced(5);
    }

    public function test_used_part_is_suggested_and_partial_refund_keeps_plan(): void
    {
        $this->fund(5, 500000);
        $no = $this->buy(5, 'NEW', 'BASIC_MONTH');
        $paid = (int) DB::table('orders')->where('order_no', $no)->value('paid_cash_cents');
        Carbon::setTestNow(now()->addDays(16)); // 10 月 31 天，用掉 16 天
        $p = $this->getJson('/api/v1/billing/admin/refunds/order-preview?company_id=5&order_no='.$no, $this->admin(900))->assertOk()->json('data');
        $this->assertSame(intdiv($paid * 15, 31), $p['suggested_cents']);
        // 只退差价：套餐不动，升级抵扣里减掉
        $r = $this->refund(5, 5000, ['order_no' => $no]);
        $this->assertSame('KEEP', $r['entitlement_action']);
        $this->assertSame([['PAID', 5000], 'BASIC'], [$this->st($no), $this->sub(5)->edition_code]);
        $this->assertSame($paid - 5000, (int) DB::table('subscription_periods')->where('order_no', $no)->value('paid_cents'));
        // 补到没用掉的金额：收回
        $r = $this->refund(5, $p['suggested_cents'] - 5000, ['order_no' => $no]);
        $this->assertSame('REVOKE', $r['entitlement_action']);
        $this->assertSame([['REFUNDED', $p['suggested_cents']], 'FREE'], [$this->st($no), $this->sub(5)->edition_code]);
        $this->balanced(5);
    }

    public function test_renew_rolls_back_and_pending_downgrade_is_cancelled(): void
    {
        $this->fund(5, 5000000);
        $a = $this->buy(5, 'NEW', 'PRO_YEAR');
        $e1 = $this->sub(5)->expires_at;
        $b = $this->buy(5, 'RENEW', 'PRO_YEAR');
        $this->ask(5, 1000000, ['order_no' => $a])->assertStatus(409); // 先退最后一张
        $paid = (int) DB::table('orders')->where('order_no', $b)->value('paid_cash_cents');
        $this->refund(5, $paid, ['order_no' => $b]);
        $s = $this->sub(5);
        $this->assertSame([$e1, $a, 'PRO'], [$s->expires_at, $s->last_order_no, $s->edition_code]);
        $d = $this->buy(5, 'DOWNGRADE', 'BASIC_YEAR');
        $this->assertSame('BASIC', $this->sub(5)->pending_edition_code);
        $this->refund(5, (int) DB::table('orders')->where('order_no', $d)->value('paid_cash_cents'), ['order_no' => $d]);
        $this->assertSame([null, 'PRO', $e1], [$this->sub(5)->pending_edition_code, $this->sub(5)->edition_code, $this->sub(5)->expires_at]);
        // 续费退掉以后，前一张又变成最后一张，可以接着退
        $this->refund(5, (int) DB::table('orders')->where('order_no', $a)->value('paid_cash_cents'), ['order_no' => $a]);
        $this->assertSame('FREE', $this->sub(5)->edition_code);
        $this->assertSame(5000000, $this->cash(5));
        $this->balanced(5);
    }

    public function test_upgrade_is_manual_and_needs_confirmation(): void
    {
        $this->fund(5, 9000000);
        $this->buy(5, 'NEW', 'BASIC_YEAR');
        $up = $this->buy(5, 'UPGRADE', 'PRO_YEAR');
        $paid = (int) DB::table('orders')->where('order_no', $up)->value('paid_cash_cents');
        $this->ask(5, $paid, ['order_no' => $up])->assertStatus(409)->assertJsonPath('code', 'REFUND_ENTITLEMENT_MANUAL')->assertJsonPath('data.entitlement', 'MANUAL');
        $this->assertSame(0, DB::table('refunds')->count());
        $r = $this->refund(5, $paid, ['order_no' => $up, 'entitlement_handled' => true]);
        $this->assertSame('MANUAL', $r['entitlement_action']);
        $this->assertSame([['REFUNDED', $paid], 'PRO'], [$this->st($up), $this->sub(5)->edition_code]); // 套餐不自动动
        $this->balanced(5);
    }

    public function test_refund_rechecks_at_approval_and_blocks_second_pending(): void
    {
        $this->fund(5, 5000000);
        $no = $this->buy(5, 'NEW', 'BASIC_YEAR');
        $paid = (int) DB::table('orders')->where('order_no', $no)->value('paid_cash_cents');
        $id = $this->ask(5, $paid, ['order_no' => $no])->assertOk()->json('data.id');
        $this->ask(5, 1, ['order_no' => $no])->assertStatus(409)->assertJsonPath('code', 'REFUND_IN_REVIEW');
        $this->postJson("/api/v1/billing/admin/refunds/{$id}/approve", [], $this->admin(900))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->buy(5, 'RENEW', 'BASIC_YEAR'); // 等审核期间又续了费
        $before = $this->cash(5);
        $this->ok($id)->assertStatus(409)->assertJsonPath('code', 'REFUND_ENTITLEMENT_CHANGED');
        $this->assertSame([$before, 'BASIC', 'PAID'], [$this->cash(5), $this->sub(5)->edition_code, $this->st($no)[0]]);
        $this->postJson("/api/v1/billing/admin/refunds/{$id}/reject", ['reason' => 'x'], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame($before, $this->cash(5));
        $this->balanced(5);
    }

    public function test_gift_paid_part_is_not_refunded_and_old_style_refund_is_stopped(): void
    {
        $this->fund(5, 400000, 100000);
        $no = $this->buy(5, 'NEW', 'BASIC_YEAR');
        $o = DB::table('orders')->where('order_no', $no)->first();
        $this->assertSame(100000, (int) $o->paid_gift_cents);
        $this->ask(5, (int) $o->paid_cash_cents + 1, ['order_no' => $no])->assertStatus(409);
        $this->ask(5, 100, ['order_no' => $no, 'recharge_no' => 'RC1'])->assertStatus(422);
        // 上线前发起、还没审的旧单：不能再按老办法扣客户的钱打出去，驳回照常解冻
        $cash = $this->cash(5);
        app(\App\Billing\WalletService::class);
        DB::transaction(fn () => app(\App\Billing\WalletService::class)->post(5, 'REFUND_FREEZE', 'RFOLD', 'refund-freeze:RFOLD', [['COMPANY_CASH', 'D', 100], ['COMPANY_FROZEN', 'C', 100]]));
        $id = DB::table('refunds')->insertGetId(['refund_no' => 'RFOLD', 'company_id' => 5, 'amount_cents' => 100, 'channel' => 'BANK_TRANSFER', 'order_no' => $no, 'reason' => 'x', 'status' => 'PENDING', 'requested_by' => 900, 'created_at' => now(), 'updated_at' => now()]);
        $this->ok($id)->assertStatus(409)->assertJsonPath('code', 'REFUND_OUTDATED');
        $this->postJson("/api/v1/billing/admin/refunds/{$id}/reject", ['reason' => 'x'], $this->admin(901))->assertOk();
        $this->assertSame($cash, $this->cash(5));
        $this->balanced(5);
    }

    // ---------------- S13-3 / S13-6：默认不变，打开选项才变 ----------------

    private function aiLimit(int $cid): int
    {
        return (int) app(\App\Billing\EntitlementService::class)->context($cid)['quotas']['ai_points'];
    }

    public function test_upgrade_quota_default_full_and_prorated_option(): void
    {
        foreach ([5 => 'full', 6 => 'prorated'] as $cid => $mode) {
            Carbon::setTestNow(Carbon::parse('2026-10-01 10:00:00', 'Asia/Shanghai'));
            config(['billing.upgrade_quota_mode' => $mode]);
            $this->fund($cid, 9000000);
            $this->buy($cid, 'NEW', 'BASIC_MONTH');
            $old = $this->aiLimit($cid);
            Carbon::setTestNow(now()->addDays(30)); // 还剩 1 天
            $this->buy($cid, 'UPGRADE', 'FLAGSHIP_YEAR');
            $full = (int) app(\App\Billing\Catalog::class)->quotas('FLAGSHIP', (int) $this->sub($cid)->edition_version)['ai_points'];
            $this->assertSame($mode === 'full' ? $full : $old + intdiv($full - $old, 30), $this->aiLimit($cid));
            $this->buy($cid, 'RENEW', 'FLAGSHIP_YEAR'); // 续上费就恢复整月
            $this->assertSame($full, $this->aiLimit($cid));
        }
    }

    public function test_grace_new_default_from_now_and_from_expiry_option(): void
    {
        foreach ([5 => 'from_now', 6 => 'from_expiry'] as $cid => $mode) {
            Carbon::setTestNow(Carbon::parse('2026-10-01 10:00:00', 'Asia/Shanghai'));
            config(['billing.grace_new_mode' => $mode]);
            $this->fund($cid, 9000000);
            $this->buy($cid, 'NEW', 'PRO_YEAR');
            $end = Carbon::parse($this->sub($cid)->expires_at);
            Carbon::setTestNow($end->copy()->addDays(6));
            $this->buy($cid, 'NEW', 'PRO_YEAR');
            $start = $mode === 'from_now' ? now() : $end;
            $this->assertSame($start->copy()->addMonthsNoOverflow(12)->toDateString(), Carbon::parse($this->sub($cid)->expires_at)->toDateString());
        }
    }

    // ---------------- 低危 ----------------

    public function test_amount_date_and_url_limits(): void
    {
        $this->postJson('/api/v1/billing/admin/credits', ['company_id' => 5, 'amount_cents' => 9200000000000000000, 'reason' => 'x'], $this->admin(900))->assertStatus(422);
        $this->postJson('/api/v1/billing/admin/wallet-adjustments', ['company_id' => 5, 'account' => 'GIFT', 'amount_cents' => -9200000000000000000, 'reason' => 'x'], $this->admin(900))->assertStatus(422);
        $this->postJson('/api/v1/billing/admin/wallet-adjustments', ['company_id' => 5, 'account' => 'GIFT', 'amount_cents' => 100, 'reason' => 'x', 'gift_expires_at' => '2126-01-01'], $this->admin(900))->assertStatus(422);
        $this->postJson('/api/v1/billing/admin/companies/5/grant', ['meter' => 'ai_points', 'qty' => 9200000000000000000, 'remark' => 'x'], $this->admin(900))->assertStatus(422);
        $this->postJson('/api/v1/billing/admin/companies/5/grant', ['meter' => 'ai_points', 'qty' => 10, 'expires_at' => '2126-01-01', 'remark' => 'x'], $this->admin(900))->assertStatus(422);
        $this->postJson('/api/v1/billing/admin/companies/5/subscription', ['edition_code' => 'FLAGSHIP', 'expires_at' => '2126-01-01', 'remark' => 'x'], $this->admin(900))->assertStatus(422)->assertJsonPath('code', 'EXPIRES_AT_TOO_FAR');
        $this->postJson('/api/v1/billing/admin/companies/5/subscription', ['edition_code' => 'FLAGSHIP', 'expires_at' => '2030-01-01', 'remark' => 'x'], $this->admin(900))->assertOk();
        $this->postJson('/api/v1/billing/admin/credits', ['company_id' => 5, 'amount_cents' => Limits::MAX_CENTS, 'reason' => 'x'], $this->admin(900))->assertOk();

        $no = $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 10000, 'channel' => 'BANK_TRANSFER'], $this->gw(5))->assertOk()->json('data.recharge_no');
        foreach (['javascript:alert(1)', 'http://169.254.169.254/latest', 'file:///etc/passwd'] as $u) {
            $this->postJson("/api/v1/billing/recharges/{$no}/receipt", ['url' => $u], $this->gw(5))->assertStatus(422)->assertJsonPath('code', 'URL_NOT_ALLOWED');
        }
        $this->postJson("/api/v1/billing/recharges/{$no}/receipt", ['file_id' => 7, 'url' => '/storage/x.png'], $this->gw(5))->assertOk();
        $this->assertNull(DB::table('recharges')->where('recharge_no', $no)->value('receipt_url'));
    }

    public function test_public_url_rules(): void
    {
        foreach (['https://oss.example/x.png', 'http://files.example.com:8080/a?b=c#d', 'https://8.8.8.8/x', 'https://xn--fiq228c.com/发票.pdf'] as $u) {
            $this->assertTrue(Limits::publicUrl($u), $u);
        }
        foreach (['', '//a.com/x', 'javascript:1', 'JaVaScript:1', 'data:text/html,1', 'ftp://a.com', 'http://localhost/x', 'http://a.localhost', 'http://127.0.0.1', 'http://127.1', 'http://2130706433', 'http://0x7f.1', 'http://0177.0.0.1',
            'http://10.0.0.1', 'http://192.168.1.2', 'http://172.16.0.1', 'http://100.64.0.1', 'http://169.254.169.254', 'http://0.0.0.0', 'http://[::1]', 'http://[fd00::1]', 'http://[::ffff:10.0.0.1]', 'http://mysql', 'http://db.internal', 'http://x.local.',
            'http://a@b.com', 'http://a.com\\@10.0.0.1', "http://a.com\n.b", ' http://a.com', 'http://１２７.0.0.1'] as $u) {
            $this->assertFalse(Limits::publicUrl($u), $u);
        }
    }
}
