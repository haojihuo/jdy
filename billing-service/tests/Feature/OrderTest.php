<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 报价 → 下单 → 余额支付（服务端定价、赠送金优先、幂等、升级折算、降级到期生效、续费顺延、资源包） */
class OrderTest extends TestCase
{
    private function quote(int $cid, array $body)
    {
        return $this->postJson('/api/v1/billing/quote', $body, $this->gw($cid));
    }

    private function order(int $cid, string $quoteId): string
    {
        return $this->postJson('/api/v1/billing/orders', ['quote_id' => $quoteId], $this->gw($cid))->assertOk()->json('data.order_no');
    }

    public function test_new_order_pay_insufficient_then_gift_first_and_idempotent(): void
    {
        $q = $this->quote(5, ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH', 'payable_cents' => 1])->assertOk()
            ->assertJsonPath('data.payable_cents', 39900)->assertJsonPath('data.amount_cents', 39900);
        $no = $this->order(5, $q->json('data.quote_id'));
        // 同一个报价重复下单：同一张订单
        $this->assertSame($no, $this->order(5, $q->json('data.quote_id')));

        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => true], $this->gw(5))
            ->assertStatus(402)->assertJsonPath('code', 'INSUFFICIENT_BALANCE')->assertJsonPath('data.need_cents', 39900)->assertJsonPath('data.balance_cents', 0);

        $this->fund(5, 30000, 10000);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => true], $this->gw(5))->assertOk()
            ->assertJsonPath('data.status', 'PAID')->assertJsonPath('data.paid_gift_cents', 10000)->assertJsonPath('data.paid_cash_cents', 29900);
        // 再付一次：不重复扣
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => true], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'PAID');
        $w = DB::table('wallets')->where('company_id', 5)->first();
        $this->assertSame(100, (int) $w->cash_cents);
        $this->assertSame(0, (int) $w->gift_cents);
        $sub = DB::table('subscriptions')->where('company_id', 5)->first();
        $this->assertSame('BASIC', $sub->edition_code);
        $this->assertSame('MONTH', $sub->cycle);
        $this->assertSame(1, DB::table('wallet_txns')->where('company_id', 5)->where('biz_type', 'ORDER_PAY')->count());
    }

    public function test_upgrade_proration(): void
    {
        // 买 BASIC 月付（实付 39900），过一半时间升 PRO：抵扣 = 实付 × 剩余比例
        $this->fund(5, 39900);
        $no = $this->order(5, $this->quote(5, ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'])->json('data.quote_id'));
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk();
        $this->quote(5, ['type' => 'NEW', 'sku_code' => 'PRO_MONTH'])->assertStatus(409)->assertJsonPath('code', 'USE_RENEW_OR_UPGRADE');
        $sub = DB::table('subscriptions')->where('company_id', 5)->first();
        $total = \Illuminate\Support\Carbon::parse($sub->started_at)->diffInSeconds(\Illuminate\Support\Carbon::parse($sub->expires_at));
        $this->travel((int) ($total / 2))->seconds();

        $q = $this->quote(5, ['type' => 'UPGRADE', 'sku_code' => 'PRO_MONTH'])->assertOk();
        $this->assertEqualsWithDelta(19950, $q->json('data.credit_cents'), 2);
        $this->assertSame($q->json('data.list_cents') - $q->json('data.credit_cents'), $q->json('data.payable_cents'));
        $no = $this->order(5, $q->json('data.quote_id'));
        $this->fund(5, $q->json('data.payable_cents'));
        $before = DB::table('subscriptions')->where('company_id', 5)->value('expires_at');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk();
        $sub = DB::table('subscriptions')->where('company_id', 5)->first();
        $this->assertSame('PRO', $sub->edition_code);
        $this->assertEquals($before, $sub->expires_at);
        $this->quote(5, ['type' => 'UPGRADE', 'sku_code' => 'BASIC_MONTH'])->assertStatus(409)->assertJsonPath('code', 'NOT_AN_UPGRADE');
    }

    public function test_admin_assigned_subscription_has_no_upgrade_credit(): void
    {
        $this->putOn(5, 'BASIC', '+15 days', 'MONTH');
        // 剩 15 天：PRO 99900×15/30 = 49950，平台指派的版本没有实付，不抵扣
        $this->quote(5, ['type' => 'UPGRADE', 'sku_code' => 'PRO_MONTH'])->assertOk()
            ->assertJsonPath('data.list_cents', 49950)->assertJsonPath('data.credit_cents', 0)->assertJsonPath('data.payable_cents', 49950);
    }

    public function test_quote_stale_after_subscription_changed(): void
    {
        $this->putOn(5, 'BASIC', '+15 days');
        $q = $this->quote(5, ['type' => 'UPGRADE', 'sku_code' => 'PRO_MONTH'])->assertOk();
        $no = $this->order(5, $q->json('data.quote_id'));
        $this->putOn(5, 'BASIC', '+20 days');
        $this->fund(5, 100000);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertStatus(409)->assertJsonPath('code', 'QUOTE_STALE');
    }

    public function test_downgrade_scheduled_and_applied_at_expiry(): void
    {
        $this->putOn(5, 'PRO', '+10 days', 'MONTH');
        $q = $this->quote(5, ['type' => 'DOWNGRADE', 'sku_code' => 'BASIC_MONTH'])->assertOk()->assertJsonPath('data.payable_cents', 39900);
        $no = $this->order(5, $q->json('data.quote_id'));
        $this->fund(5, 39900);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk();
        $sub = DB::table('subscriptions')->where('company_id', 5)->first();
        $this->assertSame('PRO', $sub->edition_code);
        $this->assertSame('BASIC', $sub->pending_edition_code);
        $this->quote(5, ['type' => 'DOWNGRADE', 'sku_code' => 'BASIC_MONTH'])->assertStatus(409)->assertJsonPath('code', 'PENDING_CHANGE_EXISTS');

        $this->travel(11)->days();
        $this->artisan('billing:lifecycle')->assertExitCode(0);
        $sub = DB::table('subscriptions')->where('company_id', 5)->first();
        $this->assertSame('BASIC', $sub->edition_code);
        $this->assertNull($sub->pending_edition_code);
        $this->assertSame('ACTIVE', $sub->status);
    }

    public function test_renew_extends_from_expiry(): void
    {
        $this->putOn(5, 'BASIC', '+10 days', 'MONTH');
        $old = DB::table('subscriptions')->where('company_id', 5)->value('expires_at');
        $q = $this->quote(5, ['type' => 'RENEW', 'sku_code' => 'BASIC_YEAR'])->assertOk()->assertJsonPath('data.payable_cents', 399000);
        $no = $this->order(5, $q->json('data.quote_id'));
        $this->fund(5, 399000);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk();
        $new = DB::table('subscriptions')->where('company_id', 5)->value('expires_at');
        $this->assertTrue(\Illuminate\Support\Carbon::parse($new)->gt(\Illuminate\Support\Carbon::parse($old)->addMonths(11)));
        $this->quote(5, ['type' => 'RENEW', 'sku_code' => 'PRO_YEAR'])->assertStatus(409)->assertJsonPath('code', 'RENEW_NOT_ALLOWED');
    }

    public function test_packs(): void
    {
        $this->quote(5, ['type' => 'PACK', 'sku_code' => 'PACK_AI_5K'])->assertStatus(409)->assertJsonPath('code', 'PACK_NOT_ALLOWED');
        $this->putOn(5, 'BASIC');
        $q = $this->quote(5, ['type' => 'PACK', 'sku_code' => 'PACK_AI_5K', 'qty' => 2])->assertOk()->assertJsonPath('data.payable_cents', 39800);
        $no = $this->order(5, $q->json('data.quote_id'));
        $this->fund(5, 39800);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk();
        $this->assertSame(10000, (int) DB::table('pack_instances')->where('company_id', 5)->where('meter_key', 'ai_points')->sum('total'));
    }

    public function test_cancel_and_timeout(): void
    {
        $this->putOn(5, 'BASIC');
        $no = $this->order(5, $this->quote(5, ['type' => 'PACK', 'sku_code' => 'PACK_SMS_1K'])->json('data.quote_id'));
        $this->postJson("/api/v1/billing/orders/{$no}/cancel", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'CANCELLED');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertStatus(409)->assertJsonPath('code', 'ORDER_NOT_PAYABLE');

        $no2 = $this->order(5, $this->quote(5, ['type' => 'PACK', 'sku_code' => 'PACK_SMS_1K'])->json('data.quote_id'));
        $this->travel(8)->days();
        $this->artisan('billing:pay-timeout')->assertExitCode(0);
        $this->assertSame('CLOSED', DB::table('orders')->where('order_no', $no2)->value('status'));
    }

    public function test_exempt_company_cannot_buy(): void
    {
        $this->quote(1, ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'])->assertStatus(409)->assertJsonPath('code', 'BILLING_EXEMPT');
    }

    /** 页面开着的时候套餐停售了：说清楚停售、怎么办；真的没有这个价格的还是原来的话。错误码不变，也不生成报价 */
    public function test_discontinued_sku_says_so(): void
    {
        DB::table('skus')->where('code', 'BASIC_MONTH')->update(['status' => 0]);
        $n = DB::table('quotes')->count();
        foreach ([['sku_code' => 'BASIC_MONTH'], ['sku_code' => 'basic', 'cycle' => 'MONTH']] as $in) {
            $this->quote(5, ['type' => 'NEW'] + $in)->assertStatus(422)->assertJsonPath('code', 'UNKNOWN_SKU')->assertJsonPath('message', '这个套餐已经停售了，请刷新页面，重新选一个')
                ->assertJsonPath('data.sku_code', strtoupper($in['sku_code']));
        }
        foreach ([['sku_code' => 'NO_SUCH'], ['sku_code' => 'NO_SUCH', 'cycle' => 'MONTH']] as $in) {
            $this->quote(5, ['type' => 'NEW'] + $in)->assertStatus(422)->assertJsonPath('code', 'UNKNOWN_SKU')->assertJsonPath('message', '没有这个价格（版本 / 周期）');
        }
        $this->assertSame($n, DB::table('quotes')->count());
    }

    /** 资源包也一样 */
    public function test_discontinued_pack_says_so(): void
    {
        DB::table('packs')->where('code', 'PACK_PTS_500')->update(['status' => 0]);
        $n = DB::table('quotes')->count();
        foreach (['PACK_PTS_500' => '这个资源包已经停售了，请刷新页面，重新选一个', 'NO_SUCH' => '没有这个资源包'] as $code => $say) {
            $this->quote(5, ['type' => 'PACK', 'sku_code' => $code])->assertStatus(422)->assertJsonPath('code', 'UNKNOWN_PACK')->assertJsonPath('message', $say)->assertJsonPath('data.sku_code', $code);
        }
        $this->assertSame($n, DB::table('quotes')->count());
    }
}
