<?php

namespace Tests\Modules\Flow;

use App\Modules\Flow\Runtime\Outbox;
use App\Modules\Flow\Runtime\PaymentService;
use Illuminate\Support\Facades\DB;

/**
 * 入驻流程自建缴费单没有 billing 单号时的超时 / 结束（product/fix-handoff/M2.md §8）：
 * 先查清再关；问不清的不关；迟到建成的单能关掉或正确入账；重复通知不重复入账、不重复退款。
 */
class LostPaymentNoTest extends FlowTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->strictBilling = true;
    }

    /** 建单应答丢了：billing 已建成，本地没单号。返回 [实例号, billing 单号] */
    private function lost(): array
    {
        $this->loseCreateReply = true;
        $no = $this->startCustomPayment();
        $this->loseCreateReply = false;
        $this->assertNull($this->payRow($no)->order_no);
        $this->assertSame('CREATING', $this->payRow($no)->status);
        $bo = (string) collect($this->billingOrders)->search(fn ($o) => $o['idempotency_key'] === $this->payRow($no)->pay_no);
        $this->assertNotSame('', $bo);

        return [$no, $bo];
    }

    /** 实例最新的缴费行 */
    private function payRow(string $no): object
    {
        return DB::table('pf_payments')->where('instance_id', $this->inst($no)->id)->orderByDesc('id')->first();
    }

    private function walletRefunds(): int
    {
        return collect($this->billingCalls)->where('path', '/typed-wallets/refund-to-cash')->count();
    }

    private function sync(): array
    {
        return app(PaymentService::class)->sync();
    }

    // ------------------------------------------------------------------ 超时

    /** 超时前查到单、没付：存回单号，两边都关 */
    public function test_expire_finds_order_and_closes_both_sides(): void
    {
        [$no, $bo] = $this->lost();
        $this->travel(73)->hours();
        $this->tick();
        $this->assertSame([$bo, 'CLOSED'], [$this->payRow($no)->order_no, $this->payRow($no)->status]);
        $this->assertSame('CLOSED', $this->billingOrders[$bo]['status']);
        $this->assertSame('expired', $this->inst($no)->status);
    }

    /** 超时时其实已付：正常入账往下走，不按超时 */
    public function test_expire_finds_paid_order_and_books_it_once(): void
    {
        [$no, $bo] = $this->lost();
        $this->billingOrders[$bo] = ['status' => 'PAID', 'paid_at' => '2026-12-15T17:30:00+00:00'] + $this->billingOrders[$bo];
        $this->travel(73)->hours();
        $this->tick();
        $this->assertSame(['PAID', '2026-12-16 01:30:00'], [$this->payRow($no)->status, $this->payRow($no)->paid_at]);
        $this->assertSame('review', $this->currentRun($no)->node_type);
        $this->assertFalse(app(PaymentService::class)->onPaid(['order_no' => $bo, 'ref_type' => PaymentService::REF_TYPE, 'ref_id' => $this->payRow($no)->id, 'status' => 'PAID']));
        $this->assertSame(1, DB::table('pf_events')->where('event_type', 'payment_paid')->count());
    }

    /** 问不清：不关、不结束，半小时后再查 */
    public function test_expire_unclear_keeps_order_and_retries(): void
    {
        [$no, $bo] = $this->lost();
        $this->lookupDown = true;
        $this->travel(73)->hours();
        $this->tick();
        $this->assertSame('CREATING', $this->payRow($no)->status);
        $this->assertSame('payment', $this->currentRun($no)->node_type);
        $this->lookupDown = false;
        $this->travel(31)->minutes();
        $this->tick();
        $this->assertSame('CLOSED', $this->payRow($no)->status);
        $this->assertSame('CLOSED', $this->billingOrders[$bo]['status']);
    }

    /** 明确没有：只关本地，没发成的建单请求也不再发 */
    public function test_expire_absent_closes_local_and_stops_resending(): void
    {
        $this->billingHook = fn (string $m, string $p) => $m === 'POST' && $p === '/orders' ? \Illuminate\Support\Facades\Http::response('', 504) : null;
        $no = $this->startCustomPayment();
        $this->billingHook = null;
        $this->travel(73)->hours();
        $this->tick();
        $this->assertSame('CLOSED', $this->payRow($no)->status);
        $this->travel(2)->hours();
        app(Outbox::class)->dispatch();
        $this->assertSame([], $this->billingOrders);
    }

    // ------------------------------------------------------------------ 流程结束

    /** 撤回时单其实已付：入账并按策略退一次；重复通知不再退 */
    public function test_end_with_paid_order_refunds_once(): void
    {
        [$no, $bo] = $this->lost();
        $this->billingOrders[$bo]['status'] = 'PAID';
        $this->endFlow($no);
        $this->assertSame('PAID', $this->payRow($no)->status);
        $this->assertNotNull($this->payRow($no)->refund_status);
        $this->assertSame(1, $this->walletRefunds());
        app(PaymentService::class)->onPaid(['order_no' => $bo, 'ref_type' => PaymentService::REF_TYPE, 'ref_id' => $this->payRow($no)->id, 'status' => 'PAID']);
        $this->sync();
        $this->assertSame(1, $this->walletRefunds());
    }

    /** 结束时问不清：先不关，sync 查清后两边都关 */
    public function test_end_unclear_is_settled_by_sync(): void
    {
        [$no, $bo] = $this->lost();
        $this->lookupDown = true;
        $this->endFlow($no);
        $this->assertSame('CREATING', $this->payRow($no)->status);
        $this->travel(5)->minutes();
        $this->sync();
        $this->assertSame('CREATING', $this->payRow($no)->status);
        $this->lookupDown = false;
        $this->sync();
        $this->assertSame([$bo, 'CLOSED'], [$this->payRow($no)->order_no, $this->payRow($no)->status]);
        $this->assertSame('CLOSED', $this->billingOrders[$bo]['status']);
    }

    /** 关了以后建单应答才到：单号存下来，billing 那张关掉 */
    public function test_late_create_reply_after_close_closes_remote(): void
    {
        [$no, $bo] = $this->lost();
        $pay = $this->payRow($no);
        DB::table('pf_payments')->where('id', $pay->id)->update(['status' => 'CLOSED']);
        $row = DB::table('pf_outbox')->where('idempotency_key', 'order:'.$pay->pay_no)->first();
        app(PaymentService::class)->onOrderCreated(['order_no' => $bo, 'status' => 'PENDING'], $row);
        app(Outbox::class)->dispatch();
        $this->assertSame([$bo, 'CLOSED'], [$this->payRow($no)->order_no, $this->payRow($no)->status]);
        $this->assertSame('CLOSED', $this->billingOrders[$bo]['status']);
    }

    /** 结束时 billing 明确没有、关了本地以后才建成，应答又丢了 */
    private function lateCreated(string $remote): array
    {
        [$no, $bo] = $this->lost();
        $late = $this->billingOrders;
        $this->billingOrders = [];
        $this->endFlow($no);
        $this->assertSame('CLOSED', $this->payRow($no)->status);
        $late[$bo]['status'] = $remote;
        $this->billingOrders = $late;
        $this->travel(31)->minutes();
        $this->sync();
        $this->assertSame($bo, $this->payRow($no)->order_no);

        return [$no, $bo];
    }

    public function test_late_created_unpaid_order_is_closed_by_sync(): void
    {
        [$no, $bo] = $this->lateCreated('PENDING');
        $this->assertSame('CLOSED', $this->payRow($no)->status);
        $this->assertSame('CLOSED', $this->billingOrders[$bo]['status']);
        $this->assertSame(0, $this->walletRefunds());
    }

    public function test_late_created_paid_order_is_booked_and_refunded(): void
    {
        [$no] = $this->lateCreated('PAID');
        $this->assertSame('PAID', $this->payRow($no)->status);
        $this->assertSame(1, $this->walletRefunds());
    }

    // ------------------------------------------------------------------ 核对

    /** 金额或企业对不上：不入账、不关，转人工 */
    public function test_mismatch_goes_to_manual(): void
    {
        [$no, $bo] = $this->lost();
        $pay = $this->payRow($no);
        $this->assertFalse(app(PaymentService::class)->onPaid(['order_no' => $bo, 'ref_type' => PaymentService::REF_TYPE, 'ref_id' => $pay->id, 'status' => 'PAID', 'amount_cents' => 1]));
        $this->assertFalse(app(PaymentService::class)->onPaid(['order_no' => $bo, 'ref_type' => PaymentService::REF_TYPE, 'ref_id' => $pay->id, 'status' => 'PAID', 'company_id' => 999]));
        $this->billingOrders[$bo]['amount_cents'] = 1;
        $this->travel(5)->minutes();
        $this->sync();
        $this->assertNull($this->payRow($no)->order_no);
        $this->assertSame('CREATING', $this->payRow($no)->status);
        $this->assertSame(1, DB::table('pt_todos')->where('ref_key', 'flow-pay-check:'.$pay->pay_no)->count());
    }

    private function endFlow(string $no): void
    {
        $e = $this->engine();
        $e->tx(fn () => $e->finish($e->lock((int) $this->inst($no)->id), 'withdrawn', '不办了', ['type' => 'user', 'id' => 10]));
    }
}
