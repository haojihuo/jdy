<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\GiftService;
use App\Modules\Core\Services\PartnerOrders;
use App\Modules\Core\Services\WalletRefunds;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * X1 复核修复（product/partner-handoff/R2-money.md P0 / P1、R1-security.md P1-4 / P1-5、R3 P1-5、R2 P2-9）的回归用例。
 * billing 全部用 CoreTestCase 的假 billing；断言 partner 发给 billing 的调用和本地状态。
 */
class X1MoneyFixTest extends CoreTestCase
{
    private function fundOps(): array
    {
        return array_values(array_filter($this->callSeq(), fn ($l) => preg_match('#^(DELETE /grants|PUT /typed-wallets/|POST /typed-wallets/|POST /orders/.+/(refund|pay))#', $l)));
    }

    private function lastCall(string $path): ?array
    {
        return collect($this->billingCalls)->where('path', $path)->last();
    }

    /** 有一张已付入驻单的认证服务商（年费 980000、保证金 500000） */
    private function paidMembership(int $cid = 100): array
    {
        $sid = $this->lifecycle()->ensureSubject($cid, null, 'ENTERPRISE', 'x'.$cid);
        $mid = $this->lifecycle()->createApplication($sid, 'SW_SP', 'SW_CERT', ['invited' => true]);
        $no = $this->lifecycle()->feeOrder($mid, 10)['order_no'];
        $this->billingCallback(['order_no' => $no, 'status' => 'PAID', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid])->assertOk();
        $this->lifecycle()->activate($mid, []);

        return [$mid, $no];
    }

    private function dualReviewRequired(): \Closure
    {
        return fn () => Http::response(['code' => 'DUAL_REVIEW_REQUIRED', 'message' => '需要双人', 'data' => []], 409);
    }

    // ------------------------------------------------------------------ R2 P0-1

    /** 自愿退出冻结期满：先把应缴额（已退出身份不计）推成 0，再带 reason_code=EXIT 退保证金 */
    public function test_p0_1_exit_deposit_refund_pushes_zero_requirement_and_exit_code(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $this->lifecycle()->startExitSettlement($mid, '不做了');
        $this->assertSame('EXITED', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        $this->travel(91)->days();
        $this->billingCalls = [];
        $this->artisan('partner:outbox')->assertSuccessful();
        $ops = $this->fundOps();
        $put = array_search('PUT /typed-wallets/100/DEPOSIT/requirement', $ops, true);
        $refund = array_search('POST /typed-wallets/refund-to-cash', $ops, true);
        $this->assertNotFalse($put, json_encode($ops));
        $this->assertNotFalse($refund);
        $this->assertTrue($put < $refund);
        $this->assertSame(0, (int) $this->lastCall('/typed-wallets/100/DEPOSIT/requirement')['body']['required_cents']);
        $this->assertSame('EXIT', $this->lastCall('/typed-wallets/refund-to-cash')['body']['reason_code']);
        $this->assertSame(500000, (int) $this->lastCall('/typed-wallets/refund-to-cash')['body']['amount_cents']);
    }

    // ------------------------------------------------------------------ R2 P1-4

    /** 有申诉中的违约账单：保证金暂缓；已执行的欠款先用冻结的保证金补缴，余额再退 */
    public function test_p1_4_appeal_postpones_then_arrears_paid_from_deposit(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $appeal = true;
        $this->billingHook = function (string $m, string $p) use (&$appeal) {
            if ($m === 'GET' && $p === '/companies/100/receivables') {
                return Http::response(['code' => 'OK', 'data' => $appeal
                    ? ['penalties_in_appeal_cents' => 10000, 'penalties' => [['order_no' => 'PN9', 'status' => 'FROZEN', 'arrears_cents' => 10000]]]
                    : ['penalties_in_appeal_cents' => 0, 'penalties' => [['order_no' => 'PN9', 'status' => 'EXECUTED', 'arrears_cents' => 20000]]]]);
            }

            return null;
        };
        $this->lifecycle()->startExitSettlement($mid, '不做了');
        $this->travel(91)->days();
        $this->artisan('partner:outbox')->assertSuccessful();
        $step = DB::table('pt_exit_settlements')->where('membership_id', $mid)->where('step', 'DEPOSIT_REFUND')->first();
        $this->assertSame('PENDING', $step->status);
        $this->assertStringContainsString('申诉', (string) $step->error);
        $this->assertNotContains('POST /typed-wallets/unfreeze', $this->callSeq());

        $appeal = false;
        $this->travel(2)->days();
        $this->artisan('partner:outbox')->assertSuccessful();
        $pay = $this->lastCall('/orders/PN9/pay');
        $this->assertNotNull($pay);
        $this->assertSame(['TYPED:DEPOSIT'], $pay['body']['sources']);
        $this->assertSame(480000, (int) $this->lastCall('/typed-wallets/refund-to-cash')['body']['amount_cents']);
        $this->assertSame('DONE', DB::table('pt_exit_settlements')->where('id', $step->id)->value('status'));
    }

    // ------------------------------------------------------------------ R2 P1-1 / P1-2 / P1-3

    /** 平台原因退出（平台页「平台原因」入口）：双人后按 PLATFORM 结算；年费按段退（续费段整段退），且在预存款转出之前 */
    public function test_p1_2_p1_3_platform_force_exit_refunds_each_segment_before_prepaid_sweep(): void
    {
        [$mid, $newNo] = $this->paidMembership();
        $renewNo = $this->lifecycle()->renewalOrder($mid)['order_no'];
        $this->billingCallback(['order_no' => $renewNo, 'status' => 'PAID', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid])->assertOk();
        $this->billingCalls = [];
        $this->postJson("/api/v1/partner/admin/memberships/{$mid}/force-exit", ['reason' => '平台关停', 'reason_type' => 'BAD'], $this->admin(900))->assertStatus(422);
        $reqId = $this->postJson("/api/v1/partner/admin/memberships/{$mid}/force-exit", ['reason' => '平台关停', 'reason_type' => 'PLATFORM'], $this->admin(900))
            ->assertStatus(202)->json('data.admin_request_id');
        $this->assertSame('PLATFORM', json_decode((string) DB::table('pt_admin_requests')->where('id', $reqId)->value('payload'), true)['reason_type']);
        $this->postJson("/api/v1/partner/admin/reviews/{$reqId}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame('EXITED', DB::table('pt_memberships')->where('id', $mid)->value('status'));

        $ops = $this->fundOps();
        $r1 = array_search('POST /orders/'.$newNo.'/refund', $ops, true);
        $r2 = array_search('POST /orders/'.$renewNo.'/refund', $ops, true);
        $this->assertNotFalse($r1, json_encode($ops));
        $this->assertNotFalse($r2);
        $sweep = array_search('POST /typed-wallets/transfer-to-cash', $ops, true);
        $this->assertNotFalse($sweep);
        $this->assertTrue(max($r1, $r2) < $sweep);
        $renew = $this->lastCall('/orders/'.$renewNo.'/refund');
        $this->assertSame(980000, (int) $renew['body']['amount_cents']); // 还没开始的续费段整段退
        $this->assertStringEndsWith(':'.$renewNo, (string) $renew['body']['idempotency_key']);
        $seg = json_decode((string) DB::table('pt_exit_settlements')->where('membership_id', $mid)->where('step', 'FEE_REFUND')->value('result'), true);
        $this->assertCount(2, $seg['segments']);
    }

    // ------------------------------------------------------------------ R2 P0-2

    /** 提前续费：当期起点不变；升级报价按段算（当期按剩余天数，未开始的续费段整段补差），不报 500 */
    public function test_p0_2_early_renewal_keeps_period_start_and_quote_per_segment(): void
    {
        [$mid] = $this->paidMembership();
        $start = DB::table('pt_memberships')->where('id', $mid)->value('period_start');
        $before = $this->lifecycle()->upgradeQuote($mid, 'SW_GOLD');
        $renewNo = $this->lifecycle()->renewalOrder($mid)['order_no'];
        $this->billingCallback(['order_no' => $renewNo, 'status' => 'PAID', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid])->assertOk();
        $this->assertSame($start, DB::table('pt_memberships')->where('id', $mid)->value('period_start'));
        $after = $this->lifecycle()->upgradeQuote($mid, 'SW_GOLD');
        // 未开始的续费段：金牌价 2980000 − 已付 980000 整段补
        $this->assertSame($before['amount_cents'] + 2000000, $after['amount_cents']);
        $this->assertGreaterThan($before['remaining_days'], $after['remaining_days']);

        // 宽限期续费：新段立即开始，period_start 换到新段起点
        $mid2 = $this->paidMembership(101)[0];
        DB::table('pt_memberships')->where('id', $mid2)->update(['status' => 'GRACE', 'expires_at' => now()->subDay(), 'grace_ends_at' => now()->addDays(10)]);
        $no2 = $this->lifecycle()->renewalOrder($mid2)['order_no'];
        $this->billingCallback(['order_no' => $no2, 'status' => 'PAID', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid2])->assertOk();
        $m2 = DB::table('pt_memberships')->where('id', $mid2)->first();
        $this->assertSame('ACTIVE', $m2->status);
        $this->assertSame(substr((string) DB::table('pt_membership_periods')->where('order_no', $no2)->value('starts_at'), 0, 16), substr((string) $m2->period_start, 0, 16));
    }

    // ------------------------------------------------------------------ R3 P1-5

    /** 升级单同时收保证金差额（入 DEPOSIT 钱包），报价里给出差额 */
    public function test_r3_upgrade_order_collects_deposit_gap(): void
    {
        [$mid] = $this->paidMembership();
        $this->wallets['DEPOSIT'] = 500000; // 金牌应缴 2000000
        $this->assertSame(1500000, $this->lifecycle()->upgradeQuote($mid, 'SW_GOLD')['deposit_gap_cents']);
        // 等同 requestUpgrade 走流程（FLOW）后缴费节点调 changeOrder；直接建变更单，避免 B 的监听器按种子里不存在的流程关单
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $to = DB::table('pt_plans')->where('code', 'SW_GOLD')->where('is_latest', true)->first();
        $cid = DB::table('pt_plan_changes')->insertGetId([
            'membership_id' => $mid, 'type' => 'UPGRADE', 'from_plan_id' => $m->plan_id, 'to_plan_id' => $to->id, 'to_plan_code' => 'SW_GOLD',
            'status' => 'FLOW', 'amount_cents' => 50000, 'open_key' => 1, 'created_by' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $r = $this->lifecycle()->changeOrder($cid, 10);
        $this->assertSame(1550000, $r['amount_cents']);
        $body = collect($this->billingCalls)->where('path', '/orders')->last()['body'];
        $dep = collect($body['lines'])->firstWhere('credit_to', 'DEPOSIT');
        $this->assertNotNull($dep, json_encode($body['lines']));
        $this->assertSame(1500000, (int) $dep['amount_cents']);
        $this->assertSame(array_sum(array_column($body['lines'], 'amount_cents')), (int) $body['amount_cents']);
    }

    // ------------------------------------------------------------------ R2 P1-8

    /** 升级单撤销后才到账：年费部分走订单退款，保证金行退回现金（不留在钱包里） */
    public function test_p1_8_payment_after_cancel_refunds_fee_and_wallet_lines(): void
    {
        [$mid] = $this->paidMembership();
        $this->wallets['DEPOSIT'] = 500000;
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $to = DB::table('pt_plans')->where('code', 'SW_GOLD')->where('is_latest', true)->first();
        $cid = DB::table('pt_plan_changes')->insertGetId([
            'membership_id' => $mid, 'type' => 'UPGRADE', 'from_plan_id' => $m->plan_id, 'to_plan_id' => $to->id, 'to_plan_code' => 'SW_GOLD',
            'status' => 'FLOW', 'amount_cents' => 50000, 'open_key' => 1, 'created_by' => 10, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $no = $this->lifecycle()->changeOrder($cid, 10)['order_no'];
        // 撤销时 billing 关单失败（企业正在付）：本地仍按撤销处理
        $this->billingHook = fn (string $mm, string $p) => $mm === 'POST' && $p === '/orders/'.$no.'/close' ? Http::response(['code' => 'ERR'], 503) : null;
        $this->lifecycle()->cancelChange($mid, 10);
        $this->assertSame('CANCELLED', DB::table('pt_plan_changes')->where('id', $cid)->value('status'));
        $this->billingHook = null;
        $this->billingCalls = [];
        $this->billingCallback(['order_no' => $no, 'status' => 'PAID', 'ref_type' => 'PT_PLAN_CHANGE', 'ref_id' => (string) $cid])->assertOk();
        $this->assertSame('SW_CERT', DB::table('pt_memberships')->where('id', $mid)->value('plan_code'));
        $this->assertNotNull($this->lastCall('/orders/'.$no.'/refund'));
        $w = $this->lastCall('/typed-wallets/refund-to-cash');
        $this->assertNotNull($w, json_encode($this->callSeq()));
        $this->assertSame(1500000, (int) $w['body']['amount_cents']);
        $this->assertSame('ptwrefund:'.$no.':DEPOSIT', $w['body']['idempotency_key']);
    }

    // ------------------------------------------------------------------ R2 P1-6 + R1 P1-4

    /** 钱包退回：预存款在主体还有在册身份时留在钱包；保证金要双人时转平台审核单，审核人必须在资金审核岗、取真实操作人 */
    public function test_p1_6_wallet_refund_review_requires_post_member_real_user(): void
    {
        $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $svc = app(WalletRefunds::class);
        $this->assertSame('KEPT', $svc->refund(100, 'PREPAID', 1000, 'k-prepaid', '测试')['status']);
        $this->assertNull($this->lastCall('/typed-wallets/transfer-to-cash'));

        $dual = true;
        $this->billingHook = function (string $m, string $p, array $b) use (&$dual) {
            return $m === 'POST' && $p === '/typed-wallets/refund-to-cash' && $dual && empty($b['approver_id'])
                ? Http::response(['code' => 'DUAL_REVIEW_REQUIRED', 'message' => '需要双人', 'data' => []], 409) : null;
        };
        $r = $svc->refund(100, 'DEPOSIT', 2000, 'k-dep', '驳回退保证金');
        $this->assertSame('REVIEW', $r['status']);
        $req = DB::table('pt_admin_requests')->where('id', $r['admin_request_id'])->first();
        $this->assertSame('WALLET_REFUND', $req->action);

        $this->reviewPostMembers([902, 904]);
        // 不在岗的人不能审；系统操作账号不能审
        $this->postJson("/api/v1/partner/admin/reviews/{$req->id}/approve", [], $this->admin(903))->assertStatus(403)->assertJsonPath('code', 'REVIEWER_NOT_IN_POST');
        $this->postJson("/api/v1/partner/admin/reviews/{$req->id}/approve", [], $this->admin(1))->assertStatus(409);
        // XB2（RB2 P1-4）：系统发起的资金单——第一位（904）只记下来，不调 billing
        $this->assertSame(0, (int) $req->requested_by);
        $this->postJson("/api/v1/partner/admin/reviews/{$req->id}/approve", [], $this->admin(904))->assertOk()->assertJsonPath('data.status', 'PENDING');
        $this->assertNull($this->lastCall('/typed-wallets/refund-to-cash')['body']['approver_id'] ?? null);
        // 审核人按网关给的真实操作人（X-Real-User-Id）认定：真实操作人是 904 本人 → 同一人不能批第二道
        $this->postJson("/api/v1/partner/admin/reviews/{$req->id}/approve", [], $this->admin(903) + ['X-Real-User-Id' => '904'])->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson("/api/v1/partner/admin/reviews/{$req->id}/approve", [], $this->admin(903) + ['X-Real-User-Id' => '902'])->assertOk();
        $last = $this->lastCall('/typed-wallets/refund-to-cash');
        $this->assertSame(902, (int) $last['body']['approver_id']);
        $this->assertSame('k-dep', $last['body']['idempotency_key']);
    }

    /** R1 P1-4：资金类人工发起（平台原因退出）发起人也必须在审核岗 */
    public function test_r1_money_request_requires_requester_in_post(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        // Y：岗里只有发起人 1 人时发起会被拒（REVIEW_POST_UNDERSTAFFED），资金动作要两人在岗
        $this->reviewPostMembers([901]);
        $this->postJson("/api/v1/partner/admin/memberships/{$mid}/force-exit", ['reason' => '平台关停', 'reason_type' => 'PLATFORM'], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'REVIEW_POST_UNDERSTAFFED');
        $this->reviewPostMembers([902]);
        $this->postJson("/api/v1/partner/admin/memberships/{$mid}/force-exit", ['reason' => '平台关停', 'reason_type' => 'PLATFORM'], $this->admin(900))->assertStatus(403);
        $id = $this->postJson("/api/v1/partner/admin/memberships/{$mid}/force-exit", ['reason' => '平台关停', 'reason_type' => 'PLATFORM'], $this->admin(901))->assertStatus(202)->json('data.admin_request_id');
        // 发起人不能自审
        $this->postJson("/api/v1/partner/admin/reviews/{$id}/approve", [], $this->admin(901))->assertStatus(409);
        // 非资金动作（伙伴原因退出）不查岗位
        $mid2 = $this->activeMembership(102, 'SW_SP', 'SW_CERT');
        $this->postJson("/api/v1/partner/admin/memberships/{$mid2}/force-exit", ['reason' => '违规'], $this->admin(900))->assertStatus(202);
    }

    // ------------------------------------------------------------------ R1 P1-5

    /** billing 回调只认回调专用口令；内容和 billing 订单对不上（未付 / 金额 / 企业）一律 409、不履约 */
    public function test_r1_p1_5_callback_token_and_billing_verification(): void
    {
        $sid = $this->lifecycle()->ensureSubject(100, null, 'ENTERPRISE', 'x');
        $mid = $this->lifecycle()->createApplication($sid, 'SW_SP', 'SW_CERT', ['invited' => true]);
        $no = $this->lifecycle()->feeOrder($mid, 10)['order_no'];
        $cb = ['order_no' => $no, 'status' => 'PAID', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid];
        // 公共内部口令（网关 / 其他服务手里都有）不能再伪造已支付
        $this->postJson('/api/v1/internal/partner/billing-callback', $cb, $this->internal(100, 'billing-service'))->assertStatus(403);
        // billing 上这张单其实没付
        $this->postJson('/api/v1/internal/partner/billing-callback', $cb, $this->callbackHeaders())->assertStatus(409)->assertJsonPath('code', 'CALLBACK_MISMATCH');
        // 付了，但金额 / 企业对不上
        $this->markBillingPaid($no, ['amount_cents' => 1]);
        $this->postJson('/api/v1/internal/partner/billing-callback', $cb, $this->callbackHeaders())->assertStatus(409);
        $this->markBillingPaid($no, ['company_id' => 999]);
        $this->postJson('/api/v1/internal/partner/billing-callback', $cb + ['amount_cents' => 1], $this->callbackHeaders())->assertStatus(409);
        $this->assertNull(DB::table('pt_billing_orders')->where('order_no', $no)->value('handled_at'));
        // 查无此单
        $this->postJson('/api/v1/internal/partner/billing-callback', ['order_no' => 'NOPE', 'status' => 'PAID'], $this->callbackHeaders())->assertStatus(409);
        // 一致才履约
        $this->markBillingPaid($no, ['company_id' => 100, 'amount_cents' => (int) DB::table('pt_billing_orders')->where('order_no', $no)->value('amount_cents')]);
        $this->postJson('/api/v1/internal/partner/billing-callback', $cb, $this->callbackHeaders())->assertOk();
        $this->assertSame('PAID', DB::table('pt_billing_orders')->where('order_no', $no)->value('status'));
        $this->assertNotNull(DB::table('pt_billing_orders')->where('order_no', $no)->value('handled_at'));
    }

    // ------------------------------------------------------------------ R2 P1-11

    /** 本地已标 CLOSED、billing 实际已付的单：poll 每 6 小时核对一次，按已付履约 */
    public function test_p1_11_poll_rechecks_closed_orders(): void
    {
        $sid = $this->lifecycle()->ensureSubject(100, null, 'ENTERPRISE', 'x');
        $mid = $this->lifecycle()->createApplication($sid, 'SW_SP', 'SW_CERT', ['invited' => true]);
        $no = $this->lifecycle()->feeOrder($mid, 10)['order_no'];
        DB::table('pt_billing_orders')->where('order_no', $no)->update(['status' => 'CLOSED', 'updated_at' => now()]);
        $this->markBillingPaid($no);
        $orders = app(PartnerOrders::class);
        $orders->poll();
        $this->assertNull(DB::table('pt_billing_orders')->where('order_no', $no)->value('handled_at')); // 不到 6 小时不查
        $this->travel(7)->hours();
        $this->assertSame(1, $orders->poll());
        $this->assertNotNull(DB::table('pt_billing_orders')->where('order_no', $no)->value('handled_at'));
    }

    // ------------------------------------------------------------------ R2 P1-5

    /** 冻结金额先落库：billing 故障后余额变了，重试仍用第一次的金额（同幂等键同金额） */
    public function test_p1_5_freeze_amount_persisted_before_billing_call(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $this->billingHook = fn (string $m, string $p) => $m === 'POST' && $p === '/typed-wallets/freeze' ? Http::response(['code' => 'ERR'], 503) : null;
        try {
            $this->lifecycle()->startExitSettlement($mid, '不做了');
        } catch (\Throwable) {
            // 资金步骤失败由补偿队列重试
        }
        $step = DB::table('pt_exit_settlements')->where('membership_id', $mid)->where('step', 'FREEZE_DEPOSIT')->first();
        $this->assertSame(500000, (int) $step->amount_cents);
        $this->billingHook = null;
        $this->wallets['DEPOSIT'] = 300000;
        $this->travel(1)->hours();
        $this->artisan('partner:outbox')->assertSuccessful();
        $freezes = collect($this->billingCalls)->where('path', '/typed-wallets/freeze')->pluck('body');
        $this->assertSame([500000], $freezes->pluck('amount_cents')->unique()->values()->all());
        $this->assertSame(1, $freezes->pluck('idempotency_key')->unique()->count());
    }

    // ------------------------------------------------------------------ R2 P1-9

    /** 升级补发礼包：同类（同计量项）只补差额，物品编码带目标档，不和原礼包撞键 */
    public function test_p1_9_upgrade_gifts_only_difference(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $gold = DB::table('pt_plans')->where('code', 'SW_GOLD')->where('is_latest', true)->first();
        app(GiftService::class)->onUpgrade($m, $gold);
        $new = DB::table('pt_gift_grants')->where('membership_id', $mid)->where('item_code', 'like', '%@SW_GOLD')->get();
        $ai = $new->filter(fn ($g) => str_starts_with((string) $g->item_code, 'AI_'))->sum('amount');
        $this->assertSame(80000, (int) $ai); // 金牌 100000 − 已发 / 待发 20000
        $this->assertSame(['AI_A@SW_GOLD', 'AI_B@SW_GOLD', 'CASH@SW_GOLD', 'EDITION@SW_GOLD'], $new->pluck('item_code')->sort()->values()->all());
        // 再调一次不重复
        app(GiftService::class)->onUpgrade($m, $gold);
        $this->assertSame($new->count(), DB::table('pt_gift_grants')->where('membership_id', $mid)->where('item_code', 'like', '%@SW_GOLD')->count());
    }

    // ------------------------------------------------------------------ R2 P2-9（总控追加）

    /** 违约账单执行后退回：billing 回调 REVERSED 回查一致后转成 billing.penalty_reversed 事件（E 侧订阅） */
    public function test_p2_9_penalty_reversed_callback_event(): void
    {
        $seen = [];
        PartnerEvents::on('billing.penalty_reversed', function (PartnerEvent $e) use (&$seen) {
            $seen[] = $e->payload['order_no'] ?? null;
        });
        $this->postJson('/api/v1/internal/partner/billing-callback', ['order_no' => 'PN77', 'status' => 'REVERSED', 'event_key' => 'PN77:REVERSED'], $this->callbackHeaders())->assertStatus(409);
        $this->billingCallback(['order_no' => 'PN77', 'status' => 'REVERSED', 'event_key' => 'PN77:REVERSED', 'company_id' => 100])->assertOk();
        $this->assertSame(['PN77'], $seen);
        $this->assertTrue(method_exists(\App\Modules\Core\Services\BillingClient::class, 'reversePenalty'));
    }
}
