<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** S13-4：手工退款不管按充值单、按订单还是按企业退，合起来不能超过企业真正付进来的钱 */
class RefundTotalCapTest extends TestCase
{
    use MarketHelpers;

    private function ask(int $amount, array $x = [])
    {
        return $this->postJson('/api/v1/billing/admin/refunds', $x + ['company_id' => 5, 'amount_cents' => $amount, 'reason' => '退款'], $this->admin(900));
    }

    private function review(int $id, string $do = 'approve')
    {
        return $this->postJson("/api/v1/billing/admin/refunds/{$id}/{$do}", ['reason' => 'x'], $this->admin(901));
    }

    private function adjust(int $amount): void
    {
        $id = $this->postJson('/api/v1/billing/admin/wallet-adjustments', ['company_id' => 5, 'account' => 'CASH', 'amount_cents' => $amount, 'reason' => 'x'], $this->admin(900))->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/wallet-adjustments/{$id}/approve", [], $this->admin(901))->assertOk();
    }

    /** 线下收款入账，返回入账单号 */
    private function credit(int $amount): string
    {
        $id = $this->postJson('/api/v1/billing/admin/credits', ['company_id' => 5, 'amount_cents' => $amount, 'reason' => '线下收款'], $this->admin(900))->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/credits/{$id}/approve", [], $this->admin(901))->assertOk();

        return (string) DB::table('wallet_adjustments')->where('id', $id)->value('adj_no');
    }

    public function test_two_ways_cannot_add_up_beyond_what_was_paid(): void
    {
        $src = $this->credit(10000);
        $this->adjust(10000); // 平台补偿 100 元，客户没付过
        $this->review((int) $this->ask(10000)->assertOk()->json('data.id'))->assertOk();
        $this->ask(1, ['recharge_no' => $src])->assertStatus(409)->assertJsonPath('code', 'REFUND_EXCEEDS_PAID')->assertJsonPath('data.refundable_cents', 0)->assertJsonPath('data.limited_by', 'COMPANY_TOTAL');
        $this->ask(1, ['order_no' => $src])->assertStatus(409); // 页面把充值单号填在 order_no 里
        $this->ask(1)->assertStatus(409);
        $this->assertSame(10000, (int) DB::table('refunds')->whereIn('status', ['PENDING', 'PROCESSING', 'APPROVED'])->sum('amount_cents'));
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
    }

    public function test_platform_decrease_lowers_the_limit_and_a_rejected_refund_gives_it_back(): void
    {
        $this->credit(10000);
        $id = (int) $this->ask(10000)->assertOk()->json('data.id');
        $this->ask(1)->assertStatus(409);
        $this->review($id, 'reject')->assertOk();
        $this->adjust(-4000);
        $this->adjust(2000);
        $this->ask(8001)->assertStatus(409)->assertJsonPath('data.refundable_cents', 8000);
        $this->ask(8000)->assertOk();
    }

    public function test_order_no_and_recharge_no_cannot_both_be_given(): void
    {
        $src = $this->credit(5000);
        $this->ask(100, ['recharge_no' => $src, 'order_no' => 'SO-1'])->assertStatus(422)->assertJsonPath('code', 'REFUND_SOURCE_CONFLICT');
        $this->assertSame(0, DB::table('refunds')->count());
        $this->ask(100, ['recharge_no' => $src])->assertOk();
    }

    /** 批准前再算一次：旧程序留下的、加起来超了的两笔，只批得过一笔 */
    public function test_limit_is_checked_again_when_approving(): void
    {
        $src = $this->credit(10000);
        $this->adjust(10000);
        $a = (int) $this->ask(10000)->assertOk()->json('data.id');
        DB::table('refunds')->where('id', $a)->update(['status' => 'REJECTED']); // 造出旧程序时能同时存在的两笔
        $b = (int) $this->ask(10000, ['recharge_no' => $src])->assertOk()->json('data.id');
        DB::table('refunds')->where('id', $a)->update(['status' => 'APPROVED']);
        $this->review($b)->assertStatus(409)->assertJsonPath('code', 'REFUND_EXCEEDS_PAID')->assertJsonPath('data.refundable_cents', 0);
        $this->assertSame('PENDING', DB::table('refunds')->where('id', $b)->value('status'));
        $this->review($b, 'reject')->assertOk(); // 驳回不受影响，钱解冻
    }

    /** 刚好退到实付：差一分能退，多一分不能退 */
    public function test_exactly_what_was_paid_can_be_refunded_and_not_one_cent_more(): void
    {
        $src = $this->credit(10000);
        $this->adjust(500); // 平台送的，不能退成现金
        $this->ask(10001)->assertStatus(409)->assertJsonPath('data.refundable_cents', 10000);
        $this->ask(10001, ['recharge_no' => $src])->assertStatus(409);
        $id = (int) $this->ask(10000, ['recharge_no' => $src])->assertOk()->json('data.id');
        $this->review($id)->assertOk();
        $this->review($id)->assertStatus(409); // 再点一次批准，不会再出一次钱
        $this->ask(1)->assertStatus(409)->assertJsonPath('data.refundable_cents', 0);
        $this->assertSame([500, 0], [$this->cash(), (int) DB::table('wallets')->where('company_id', 5)->value('frozen_cents')]);
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
    }

    /** 分好几次退，几种填法混着来：合起来到实付为止 */
    public function test_many_partial_refunds_mixed_ways_stop_at_the_total(): void
    {
        $a = $this->credit(6000);
        $b = $this->credit(4000);
        $this->adjust(10000);
        $this->review((int) $this->ask(3333, ['recharge_no' => $a])->assertOk()->json('data.id'))->assertOk();
        $this->ask(2668, ['recharge_no' => $a])->assertStatus(409)->assertJsonPath('data.refundable_cents', 2667); // 这一笔充值自己的上限
        $this->review((int) $this->ask(3333)->assertOk()->json('data.id'))->assertOk();
        $this->review((int) $this->ask(3333, ['recharge_no' => $b])->assertOk()->json('data.id'))->assertOk();
        $this->ask(2, ['recharge_no' => $b])->assertStatus(409)->assertJsonPath('data.refundable_cents', 1)->assertJsonPath('data.limited_by', 'COMPANY_TOTAL');
        $this->ask(1, ['recharge_no' => $b])->assertOk();
        foreach ([['recharge_no' => $a], ['recharge_no' => $b], []] as $x) {
            $this->ask(1, $x)->assertStatus(409);
        }
        $this->assertSame(10000, $this->out());
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
    }

    /** 订单用赠送金抵过一部分：只退真付的现金那部分，赠送金不变成现金 */
    public function test_part_paid_with_gift_only_the_cash_part_is_refundable(): void
    {
        $src = $this->credit(30000);
        $this->fund(5, 0, 9900);
        $no = $this->buyBasic(true);
        $o = DB::table('orders')->where('order_no', $no)->first();
        $this->assertSame([30000, 9900], [(int) $o->paid_cash_cents, (int) $o->paid_gift_cents]);
        $this->adjust(50000); // 平台先把钱补到余额，才有得退
        $this->ask(30001, ['order_no' => $no])->assertStatus(409)->assertJsonPath('data.refundable_cents', 30000);
        $this->review((int) $this->ask(30000, ['order_no' => $no])->assertOk()->json('data.id'))->assertOk();
        $this->ask(1, ['recharge_no' => $src])->assertStatus(409)->assertJsonPath('data.limited_by', 'COMPANY_TOTAL'); // 换成按充值单也不行
        $this->ask(1)->assertStatus(409);
        $this->assertSame(30000, $this->out());
    }

    /** 余额花掉一部分：没花的能退；花掉的，平台补回余额以后才能退，合起来还是不超过实付 */
    public function test_part_of_the_balance_already_spent(): void
    {
        $src = $this->credit(100000);
        $this->buyBasic(false);
        $this->ask(60101)->assertStatus(402); // 余额只剩 601 元
        $this->review((int) $this->ask(60100)->assertOk()->json('data.id'))->assertOk();
        $this->adjust(39901);
        $this->ask(39901, ['recharge_no' => $src])->assertStatus(409)->assertJsonPath('data.refundable_cents', 39900);
        $this->ask(39900, ['recharge_no' => $src])->assertOk();
        $this->ask(1, ['recharge_no' => $src])->assertStatus(409);
        $this->assertSame([1, 100000], [$this->cash(), $this->out()]);
    }

    /** 一家企业退满了，不影响别家 */
    public function test_limit_is_per_company(): void
    {
        $this->credit(1000);
        $this->ask(1000)->assertOk();
        $this->fund(6, 700);
        $this->ask(701, ['company_id' => 6])->assertStatus(409);
        $this->ask(700, ['company_id' => 6])->assertOk();
    }

    private function cash(): int
    {
        return (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents');
    }

    /** 已经退了或正要退的合计 */
    private function out(): int
    {
        return (int) DB::table('refunds')->where('company_id', 5)->whereIn('status', ['PENDING', 'PROCESSING', 'APPROVED'])->sum('amount_cents');
    }

    /** 买一个月基础版（399 元），用余额付 */
    private function buyBasic(bool $useGift): string
    {
        $q = $this->postJson('/api/v1/billing/quote', ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'], $this->gw(5))->assertOk()->json('data.quote_id');
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q], $this->gw(5))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => $useGift], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'PAID');

        return $no;
    }
}
