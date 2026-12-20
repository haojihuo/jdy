<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\PartnerOrders;
use Illuminate\Support\Facades\DB;

/**
 * 建单应答丢了、本地没有 billing 单号（product/fix-handoff/M2.md §8）：
 * 按我方单号只查不建地补回单号；付款回调能按我方单号对上；已付只开通一次；开通不了的退款或转人工；问不清的不关。
 */
class LostOrderNoTest extends CoreTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->strictBilling = true;
    }

    /** 申请中的身份 + 一张应答丢了的入驻缴费单（billing 已建成，本地没单号），返回 [身份, billing 单号] */
    private function lostFee(): array
    {
        $sid = $this->lifecycle()->ensureSubject(100, null, 'ENTERPRISE', 'x');
        $mid = $this->lifecycle()->createApplication($sid, 'SW_SP', 'SW_CERT', ['invited' => true]);
        $this->loseCreateReply = $this->lookupDown = true;
        try {
            $this->lifecycle()->feeOrder($mid, 10);
            $this->fail('应答丢失应当报错');
        } catch (\App\Support\PartnerException $e) {
            $this->assertSame('UPSTREAM_UNAVAILABLE', $e->errorCode);
        }
        $this->loseCreateReply = $this->lookupDown = false;
        $this->assertCount(1, $this->billingOrders);
        $row = $this->row('PTN-'.$mid);
        $this->assertNull($row->order_no);
        $this->assertSame('PENDING', $row->status);

        return [$mid, (string) array_key_first($this->billingOrders)];
    }

    private function row(string $requestNo): object
    {
        return DB::table('pt_billing_orders')->where('request_no', $requestNo)->first();
    }

    private function creates(): int
    {
        return count(array_filter($this->callSeq(), fn ($c) => $c === 'POST /orders'));
    }

    private function notifyPaid(string $no, array $extra = []): \Illuminate\Testing\TestResponse
    {
        $o = $this->billingOrders[$no];

        return $this->postJson('/api/v1/internal/partner/billing-callback', $extra + [
            'event_key' => $no.':'.$o['status'], 'order_no' => $no, 'status' => $o['status'], 'type' => $o['type'], 'company_id' => $o['company_id'],
            'amount_cents' => $o['amount_cents'], 'ref_type' => $o['ref_type'], 'ref_id' => $o['ref_id'], 'idempotency_key' => $o['idempotency_key'],
        ], $this->callbackHeaders());
    }

    private function newPeriods(int $mid): int
    {
        return DB::table('pt_membership_periods')->where('membership_id', $mid)->where('kind', 'NEW')->count();
    }

    private function refunds(string $no): array
    {
        return collect($this->billingCalls)->where('path', '/orders/'.$no.'/refund')->values()->all();
    }

    /** billing 给的付款时间带时区：要先换成北京时间再存，否则数据库时区不是北京时会差出半天，按日期统计收入就算错天 */
    public function test_paid_at_is_stored_in_beijing_time(): void
    {
        [$mid, $no] = $this->lostFee();
        $this->billingOrders[$no] = ['status' => 'PAID', 'paid_at' => '2026-12-15T17:30:00+00:00'] + $this->billingOrders[$no];
        $this->notifyPaid($no)->assertOk();
        $this->assertSame('2026-12-16 01:30:00', $this->row('PTN-'.$mid)->paid_at);
        $this->assertSame('2026-12-16 01:30:00', DB::table('pt_membership_periods')->where('membership_id', $mid)->value('paid_at'));
    }

    // ------------------------------------------------------------------ 重现：钱收了，没开通

    /** 回调按我方单号对上：存回单号并开通；重复通知、之后再轮询都不重复开通 */
    public function test_paid_callback_matches_by_request_no_and_fulfils_once(): void
    {
        [$mid, $no] = $this->lostFee();
        $this->billingOrders[$no]['status'] = 'PAID';
        $this->notifyPaid($no)->assertOk()->assertJsonPath('data.handled', true);
        $this->assertSame($no, $this->row('PTN-'.$mid)->order_no);
        $this->assertSame('PAID', $this->row('PTN-'.$mid)->status);
        $this->assertSame(1, $this->newPeriods($mid));

        $this->notifyPaid($no)->assertOk()->assertJsonPath('data.handled', false);
        $this->travel(10)->minutes();
        app(PartnerOrders::class)->poll();
        $this->assertSame(1, $this->newPeriods($mid));
        $this->assertSame(1, DB::table('pt_events')->where('type', 'billing.order_paid')->count());
        $this->assertSame([], $this->refunds($no));
    }

    /** 回调也丢了：轮询按我方单号补回单号并开通，期间不再建单 */
    public function test_poll_recovers_lost_number_without_creating(): void
    {
        [$mid, $no] = $this->lostFee();
        $this->billingOrders[$no]['status'] = 'PAID';
        $creates = $this->creates();
        $this->travel(3)->minutes();
        $this->assertSame(1, app(PartnerOrders::class)->poll());
        $this->assertSame($no, $this->row('PTN-'.$mid)->order_no);
        $this->assertSame(1, $this->newPeriods($mid));
        $this->assertSame($creates, $this->creates());
        $this->assertSame(0, app(PartnerOrders::class)->poll());
    }

    /** 充值没带 request_id：每次都是新单号，重试补不回来，只能靠当场反查 / 轮询 */
    public function test_topup_lost_reply_is_recovered_in_place(): void
    {
        $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $this->loseCreateReply = true;
        $r = $this->postJson('/api/v1/partner/wallets/PREPAID/topup', ['amount_cents' => 200000], $this->gw(100, 10, 'super_admin'))->assertOk();
        $no = (string) array_key_last($this->billingOrders);
        $r->assertJsonPath('data.order_no', $no);
        $this->assertSame(1, DB::table('pt_billing_orders')->where('type', 'WALLET_TOPUP')->where('order_no', $no)->count());
        $this->billingOrders[$no]['status'] = 'PAID';
        $this->notifyPaid($no)->assertOk()->assertJsonPath('data.handled', true);
    }

    // ------------------------------------------------------------------ 核对

    /** 企业或金额对不上：不存单号、不开通，转人工；轮询和回调一样 */
    public function test_mismatch_is_not_adopted_and_goes_to_manual(): void
    {
        foreach (['amount_cents' => 1, 'company_id' => 999] as $k => $v) {
            $this->billingOrders = [];
            DB::table('pt_memberships')->update(['live_key' => null]);
            [$mid, $no] = $this->lostFee();
            $this->billingOrders[$no] = [$k => $v, 'status' => 'PAID'] + $this->billingOrders[$no];
            $this->notifyPaid($no)->assertStatus(409)->assertJsonPath('code', 'CALLBACK_MISMATCH');
            $this->travel(3)->minutes();
            $this->assertSame(0, app(PartnerOrders::class)->poll());
            $this->assertNull($this->row('PTN-'.$mid)->order_no);
            $this->assertSame(0, $this->newPeriods($mid));
            $this->assertSame(1, DB::table('pt_todos')->where('ref_key', 'order-check:PTN-'.$mid)->where('status', 'OPEN')->count());
        }
    }

    /** 回调体里的幂等键不可信：以 billing 订单上的为准 */
    public function test_callback_key_is_verified_against_billing(): void
    {
        [$mid, $no] = $this->lostFee();
        $amount = $this->billingOrders[$no]['amount_cents'];
        $this->billingOrders['BO_OTHER'] = ['order_no' => 'BO_OTHER', 'status' => 'PAID', 'company_id' => 100, 'type' => 'PARTNER_FEE', 'amount_cents' => $amount, 'idempotency_key' => 'PF-X', 'ref_type' => 'partner_flow_payment', 'ref_id' => '0'];
        $this->notifyPaid('BO_OTHER', ['idempotency_key' => 'PTN-'.$mid])->assertOk()->assertJsonPath('data.ours', false);
        $this->assertNull($this->row('PTN-'.$mid)->order_no);
        $this->assertSame(0, $this->newPeriods($mid));
    }

    /** 上次的单其实建成了、这次金额变了：继续用那张，不留下对不上的本地金额 */
    public function test_retry_with_changed_amount_keeps_existing_order(): void
    {
        $orders = app(PartnerOrders::class);
        $make = fn (int $c) => $orders->create('PTW-100-t1', 100, 'WALLET_TOPUP', null, PartnerOrders::REF_TOPUP, 'PREPAID', $c, [['kind' => 'PREPAID', 'amount_cents' => $c, 'target_wallet_type' => 'PREPAID']], '充值', 10, 'PREPAID');
        $this->billingDown = true;
        try {
            $make(1000);
        } catch (\Throwable) {
        }
        $this->billingDown = false;
        // 确实没建成：按新金额建，本地金额跟着变
        $this->loseCreateReply = $this->lookupDown = true;
        try {
            $make(2000);
        } catch (\Throwable) {
        }
        $this->assertSame(1000, (int) $this->row('PTW-100-t1')->amount_cents); // 问不清时不改、也不建
        $this->assertCount(0, $this->billingOrders);
        $this->lookupDown = false;
        $no = $make(2000)['order_no'];
        $this->loseCreateReply = false;
        $this->assertSame(2000, (int) $this->row('PTW-100-t1')->amount_cents);
        // 已建成、单号又丢了：沿用原单
        DB::table('pt_billing_orders')->where('request_no', 'PTW-100-t1')->update(['order_no' => null]);
        $r = $make(3000);
        $this->assertSame([$no, 2000], [$r['order_no'], $r['amount_cents']]);
        $this->assertCount(1, $this->billingOrders);
    }

    /** 补回来的单早已在 billing 过期：不把过期单交给企业付，换新单号重建 */
    public function test_retry_after_expiry_builds_new_order(): void
    {
        [$mid, $no] = $this->lostFee();
        $this->billingOrders[$no]['status'] = 'CLOSED';
        $r = $this->lifecycle()->feeOrder($mid, 10);
        $this->assertNotSame($no, $r['order_no']);
        $this->assertSame('CLOSED', $this->row('PTN-'.$mid)->status);
        $this->assertSame('PENDING', $this->billingOrders[$r['order_no']]['status']);
    }

    /** 关单后重建的那张还有效时，再点缴费沿用它；它的单号也丢了同样能补回来 */
    public function test_rebuilt_order_is_reused(): void
    {
        [$mid, $no] = $this->lostFee();
        $this->billingOrders[$no]['status'] = 'CLOSED';
        $no2 = $this->lifecycle()->feeOrder($mid, 10)['order_no'];
        $this->assertSame($no2, $this->lifecycle()->feeOrder($mid, 10)['order_no']);
        DB::table('pt_billing_orders')->where('order_no', $no2)->update(['order_no' => null]);
        $this->assertSame($no2, $this->lifecycle()->feeOrder($mid, 10)['order_no']);
        $this->assertCount(2, $this->billingOrders);
    }

    // ------------------------------------------------------------------ 关单

    /** 撤回申请：没有单号的先查清再关，billing 那张也关掉 */
    public function test_withdraw_closes_remote_order_found_by_request_no(): void
    {
        [$mid, $no] = $this->lostFee();
        $this->lifecycle()->withdraw($mid, '不办了', 10);
        $this->assertSame('CLOSED', $this->billingOrders[$no]['status']);
        $this->assertSame('CLOSED', $this->row('PTN-'.$mid)->status);
    }

    /** 撤回时问不清：不关，进队列；查清后发现已付 → 全额退回，不开通 */
    public function test_withdraw_unclear_is_retried_and_paid_order_is_refunded(): void
    {
        [$mid, $no] = $this->lostFee();
        $this->lookupDown = true;
        $this->lifecycle()->withdraw($mid, '不办了', 10);
        $this->assertSame('PENDING', $this->row('PTN-'.$mid)->status);
        $this->billingOrders[$no]['status'] = 'PAID';
        $this->travel(2)->minutes();
        $this->artisan('partner:outbox');
        $this->assertSame('PENDING', $this->row('PTN-'.$mid)->status);
        $this->lookupDown = false;
        $this->travel(10)->minutes();
        $this->artisan('partner:outbox')->assertSuccessful();
        $this->assertSame('PAID', $this->row('PTN-'.$mid)->status);
        $this->assertNotNull($this->row('PTN-'.$mid)->handled_at);
        $this->assertCount(1, $this->refunds($no));
        $this->assertSame('ptrefund:'.$no, $this->refunds($no)[0]['body']['idempotency_key']);
        $this->notifyPaid($no)->assertOk();
        $this->assertCount(1, $this->refunds($no));
    }

    /** 明确没有才关本地；关了以后迟到建成的单被关掉，已付的照常处理 */
    public function test_late_created_order_after_local_close_is_closed(): void
    {
        [$mid, $no] = $this->lostFee();
        $late = $this->billingOrders;
        $this->billingOrders = [];
        $this->lifecycle()->withdraw($mid, '不办了', 10);
        $this->assertSame('CLOSED', $this->row('PTN-'.$mid)->status);
        $this->billingOrders = $late;
        $this->travel(31)->minutes();
        app(PartnerOrders::class)->poll();
        $this->assertSame($no, $this->row('PTN-'.$mid)->order_no);
        $this->assertSame('CLOSED', $this->billingOrders[$no]['status']);
    }

    /** 旧版 billing 没有反查接口（404）：不能当成「没有这张单」 */
    public function test_missing_lookup_route_is_not_treated_as_absent(): void
    {
        [$mid] = $this->lostFee();
        $this->billingHook = fn (string $m, string $p) => $p === '/orders-by-key' ? \Illuminate\Support\Facades\Http::response(['code' => 'NOT_FOUND', 'message' => '资源不存在'], 404) : null;
        $this->lifecycle()->withdraw($mid, '不办了', 10);
        $this->travel(2)->days();
        app(PartnerOrders::class)->poll();
        $this->assertSame('PENDING', $this->row('PTN-'.$mid)->status);
    }

    // ------------------------------------------------------------------ 只开通一次 / 不悄悄丢

    /** 旧单关掉后迟到建成、新旧两张都被付了：只开通一次，后到的退回 */
    public function test_second_paid_order_for_same_fee_is_refunded(): void
    {
        [$mid, $no] = $this->lostFee();
        DB::table('pt_billing_orders')->where('request_no', 'PTN-'.$mid)->update(['status' => 'CLOSED']);
        $no2 = $this->lifecycle()->feeOrder($mid, 10)['order_no'];
        $this->assertNotSame($no, $no2);
        $this->billingOrders[$no2]['status'] = 'PAID';
        $this->notifyPaid($no2)->assertOk()->assertJsonPath('data.handled', true);
        $this->billingOrders[$no]['status'] = 'PAID';
        $this->notifyPaid($no)->assertOk()->assertJsonPath('data.handled', true);
        $this->assertSame(1, $this->newPeriods($mid));
        $this->assertCount(1, $this->refunds($no));
        $this->assertCount(0, $this->refunds($no2));
    }

    /** 开通报错：钱不丢、平台有待办，恢复后自动开通并销掉待办；也不挡住同批其他单 */
    public function test_fulfil_failure_raises_todo_then_recovers(): void
    {
        [$mid, $no] = $this->lostFee();
        $this->billingOrders[$no]['status'] = 'PAID';
        $boom = true;
        PartnerOrders::fulfiller(PartnerOrders::REF_MEMBERSHIP, function (object $o, array $cb) use (&$boom) {
            if ($boom) {
                throw new \RuntimeException('boom');
            }
            $this->lifecycle()->onMembershipPaid($o, $cb);
        });
        $this->travel(3)->minutes();
        $this->assertSame(0, app(PartnerOrders::class)->poll());
        $this->assertNull($this->row('PTN-'.$mid)->handled_at);
        $todo = fn () => DB::table('pt_todos')->where('ref_key', 'order-fulfil:'.$no)->value('status');
        $this->assertSame('OPEN', $todo());
        $boom = false;
        $this->assertSame(1, app(PartnerOrders::class)->poll());
        $this->assertSame(1, $this->newPeriods($mid));
        $this->assertSame('DONE', $todo());
    }

    /** 我方类型的已付单、本地完全没有记录：转人工，不是只记个事件 */
    public function test_paid_order_without_local_row_goes_to_manual(): void
    {
        $this->billingOrders['BO_GHOST'] = ['order_no' => 'BO_GHOST', 'status' => 'PAID', 'company_id' => 100, 'type' => 'PARTNER_FEE', 'amount_cents' => 5000, 'idempotency_key' => 'PTN-777', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => '777'];
        $this->notifyPaid('BO_GHOST')->assertOk()->assertJsonPath('data.ours', false);
        $this->notifyPaid('BO_GHOST')->assertOk();
        $this->assertSame(1, DB::table('pt_todos')->where('ref_key', 'order-check:PTN-777')->count());
    }
}
