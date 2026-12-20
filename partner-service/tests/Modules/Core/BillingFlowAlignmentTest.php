<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\Core\Events\PartnerEvents;
use App\Modules\Core\Services\BillingClient;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * 联调对齐（H：billing 回调 / 退款封顶 / 礼包收回 / 保证金双人；B：撤销已付升级退款、恢复、自然人渠道门槛）。
 */
class BillingFlowAlignmentTest extends CoreTestCase
{
    private function billingCb(array $cb): \Illuminate\Testing\TestResponse
    {
        return $this->billingCallback($cb);
    }

    public function test_callback_event_key_idempotent_and_unknown_status_ok(): void
    {
        $seen = [];
        PartnerEvents::on('billing.*', function (PartnerEvent $e) use (&$seen) {
            $seen[] = $e->type;
        });
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $no = $this->lifecycle()->renewalOrder($mid)['order_no'];
        $this->billingCb(['order_no' => $no, 'status' => 'PAID', 'event_key' => $no.':PAID', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid])->assertOk();
        $this->billingCb(['order_no' => $no, 'status' => 'PAID', 'event_key' => $no.':PAID', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid])->assertOk();
        // 两笔部分退款：event_key 不同，各收一次；重放不重复
        foreach (['R1', 'R2', 'R2'] as $r) {
            $this->billingCb(['order_no' => $no, 'status' => 'REFUNDED', 'event_key' => $no.':REFUNDED:'.$r, 'refund_no' => $r, 'refund_cents' => 100, 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid])->assertOk();
        }
        $this->billingCb(['order_no' => 'PN1', 'status' => 'FROZEN', 'event_key' => 'PN1:FROZEN', 'penalty' => ['penalty_no' => 'PN1']])->assertOk();
        $this->billingCb(['order_no' => 'PN1', 'status' => 'EXECUTED', 'event_key' => 'PN1:EXECUTED'])->assertOk();
        $this->billingCb(['order_no' => $no, 'status' => 'SOMETHING_NEW', 'event_key' => $no.':X'])->assertOk();
        $this->assertSame(1, count(array_filter($seen, fn ($t) => $t === 'billing.order_paid')));
        $this->assertSame(2, count(array_filter($seen, fn ($t) => $t === 'billing.order_refunded')));
        $this->assertContains('billing.penalty_frozen', $seen);
        $this->assertContains('billing.penalty_executed', $seen);
        $this->assertSame(1, DB::table('pt_membership_periods')->where('order_no', $no)->count());
    }

    public function test_penalty_needs_distinct_operator_and_approver(): void
    {
        $b = app(BillingClient::class);
        try {
            $b->createPenalty(100, ['amount_cents' => 100, 'operator_id' => 5, 'approver_id' => 5, 'reason' => 'x']);
            $this->fail('same operator/approver must be rejected');
        } catch (PartnerException $e) {
            $this->assertSame('DUAL_REVIEW_REQUIRED', $e->errorCode);
        }
        $b->createPenalty(100, ['amount_cents' => 100, 'operator_id' => 5, 'approver_id' => 6, 'reason' => 'x']);
        $call = collect($this->billingCalls)->firstWhere('path', '/penalties');
        $this->assertSame([5, 6], [$call['body']['operator_id'], $call['body']['approver_id']]);
    }

    public function test_refund_capped_by_refundable(): void
    {
        $this->billingHook = function (string $m, string $path, array $body) {
            if (str_ends_with($path, '/refund') && ! str_ends_with((string) ($body['idempotency_key'] ?? ''), ':cap')) {
                return Http::response(['code' => 'REFUND_EXCEEDS_PAID', 'message' => '超额', 'data' => ['refundable_cents' => 300]], 409);
            }

            return null;
        };
        app(BillingClient::class)->refundOrder(100, 'BO1', 1000, 'k1', '测试');
        $refunds = array_values(array_filter($this->billingCalls, fn ($c) => str_ends_with($c['path'], '/refund')));
        $this->assertCount(2, $refunds);
        $this->assertSame(300, $refunds[1]['body']['amount_cents']);
        $this->assertSame('k1:cap', $refunds[1]['body']['idempotency_key']);
    }

    public function test_gift_ref_uses_h_shape_and_revoke_path(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $g = DB::table('pt_gift_grants')->where('membership_id', $mid)->where('status', 'GRANTED')->first();
        $this->assertNotNull($g);
        $this->assertSame('ptgift:'.$g->id.'@0', $g->billing_ref);
        $this->billingCalls = [];
        $this->lifecycle()->startExitSettlement($mid, '不做了');
        $this->assertContains('POST /gifts/'.rawurlencode('ptgift:'.$g->id.'@0').'/revoke', $this->callSeq('/gifts/'));
    }

    public function test_deposit_refund_dual_review_via_reviews(): void
    {
        $this->billingHook = function (string $m, string $path, array $body) {
            if ($path === '/typed-wallets/refund-to-cash' && empty($body['approver_id'])) {
                return Http::response(['code' => 'DUAL_REVIEW_REQUIRED', 'message' => '需要复核人'], 409);
            }

            return null;
        };
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $this->lifecycle()->startExitSettlement($mid, '不做了');
        foreach (DB::table('pt_exit_obligations')->where('membership_id', $mid)->where('status', 'OPEN')->pluck('id') as $oid) {
            $this->postJson('/api/v1/internal/partner/obligations/'.$oid.'/resolve', ['note' => 'ok'], $this->internal())->assertOk();
        }
        $this->travel(91)->days();
        $this->artisan('partner:outbox')->assertSuccessful();
        $step = DB::table('pt_exit_settlements')->where('membership_id', $mid)->where('step', 'DEPOSIT_REFUND')->first();
        $this->assertSame('REVIEW', $step->status);
        $req = DB::table('pt_admin_requests')->where('action', 'DEPOSIT_REFUND')->first();
        $this->assertNotNull($req);
        // XB2（RB2 P1-4）：系统发起（requested_by=0）的资金单要两位不同的审核人：第一位只记下来，第二位才执行
        $this->assertSame(0, (int) $req->requested_by);
        $this->postJson("/api/v1/partner/admin/reviews/{$req->id}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'PENDING');
        $this->assertSame('REVIEW', DB::table('pt_exit_settlements')->where('id', $step->id)->value('status'));
        $this->postJson("/api/v1/partner/admin/reviews/{$req->id}/approve", [], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson("/api/v1/partner/admin/reviews/{$req->id}/approve", [], $this->admin(902))->assertOk();
        $this->assertSame('DONE', DB::table('pt_exit_settlements')->where('id', $step->id)->value('status'));
        $last = collect($this->billingCalls)->where('path', '/typed-wallets/refund-to-cash')->last();
        $this->assertSame(902, (int) $last['body']['approver_id']);
        $this->assertNotSame((int) $last['body']['operator_id'], 902);
    }

    private function paidFlowUpgrade(int $mid): array
    {
        // 等同 requestUpgrade 走流程（status=FLOW）；直接建单，避免 B 的监听器按不存在的流程编码把单子关掉
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $to = DB::table('pt_plans')->where('code', 'SW_GOLD')->where('is_latest', true)->first();
        $r = ['change_id' => DB::table('pt_plan_changes')->insertGetId([
            'membership_id' => $mid, 'type' => 'UPGRADE', 'from_plan_id' => $m->plan_id, 'to_plan_id' => $to->id, 'to_plan_code' => 'SW_GOLD',
            'status' => 'FLOW', 'amount_cents' => 50000, 'open_key' => 1, 'created_by' => 10, 'created_at' => now(), 'updated_at' => now(),
        ])];
        $order = $this->lifecycle()->changeOrder($r['change_id'], 10);
        $this->billingCb(['order_no' => $order['order_no'], 'status' => 'PAID', 'event_key' => $order['order_no'].':PAID', 'ref_type' => 'PT_PLAN_CHANGE', 'ref_id' => (string) $r['change_id']])->assertOk();

        return [$r['change_id'], $order['order_no']];
    }

    public function test_cancel_paid_flow_upgrade_refunds_to_cash(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        [$cid, $no] = $this->paidFlowUpgrade($mid);
        $this->assertSame('FLOW', DB::table('pt_plan_changes')->where('id', $cid)->value('status'));
        $this->billingCalls = [];
        $this->lifecycle()->cancelChange($mid, 10);
        $this->assertSame('CANCELLED', DB::table('pt_plan_changes')->where('id', $cid)->value('status'));
        $this->assertSame(['POST /orders/'.$no.'/refund'], $this->callSeq('/orders/'));
        $refund = collect($this->billingCalls)->firstWhere('path', '/orders/'.$no.'/refund');
        $this->assertSame('CASH', $refund['body']['to']);
        $this->assertSame(0, DB::table('pt_membership_periods')->where('order_no', $no)->whereNull('voided_at')->count());
    }

    public function test_apply_plan_change_now_closes_flow_changes(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        [$cid] = $this->paidFlowUpgrade($mid);
        $this->lifecycle()->applyPlanChange($mid, 'SW_GOLD', 'NOW');
        $this->assertSame('APPLIED', DB::table('pt_plan_changes')->where('id', $cid)->value('status'));
        $this->assertSame(0, DB::table('pt_plan_changes')->where('membership_id', $mid)->whereNotNull('open_key')->count());
        $this->assertSame('SW_GOLD', DB::table('pt_memberships')->where('id', $mid)->value('plan_code'));
    }

    public function test_reactivate_via_flow_event_and_pending_payment(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $this->lifecycle()->deactivate($mid, '停用', 900);
        // 停用期间缴续费（恢复流程的缴费节点）：先挂起，不续期
        $no = $this->lifecycle()->renewalOrder($mid)['order_no'];
        $this->billingCb(['order_no' => $no, 'status' => 'PAID', 'event_key' => $no.':PAID', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid])->assertOk();
        $this->assertSame('DEACTIVATED', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        $this->assertNull(DB::table('pt_membership_periods')->where('order_no', $no)->value('starts_at'));

        PartnerEvents::emit('flow.reactivate_approved', ['membership_id' => $mid, 'instance_no' => 'PA1'], 'flow.reactivate_approved:PA1');
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $this->assertSame('ACTIVE', $m->status);
        $this->assertSame('PA1', $m->current_flow_instance_id);
        $this->assertNotNull(DB::table('pt_membership_periods')->where('order_no', $no)->value('starts_at'));
        $this->assertTrue(now()->addMonths(11)->lessThan($m->expires_at));
        $this->assertTrue(DB::table('pt_events')->where('type', 'membership.reactivated')->exists());
        // 幂等
        $this->lifecycle()->reactivate($mid, ['instance_no' => 'PA1']);
        $this->assertSame(1, DB::table('pt_events')->where('type', 'membership.reactivated')->count());
    }

    public function test_reactivate_unpaid_gives_grace_window_or_requires_payment(): void
    {
        $mid = $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $this->lifecycle()->deactivate($mid, '停用', 900);
        DB::table('pt_memberships')->where('id', $mid)->update(['expires_at' => now()->subDays(40)]);
        try {
            $this->lifecycle()->reactivate($mid, ['require_payment' => true]);
            $this->fail('should require payment');
        } catch (PartnerException $e) {
            $this->assertSame('PAYMENT_REQUIRED', $e->errorCode);
        }
        $this->lifecycle()->reactivate($mid, ['instance_no' => 'PA2']);
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $this->assertSame('ACTIVE', $m->status);
        $this->assertTrue(now()->addDays(20)->greaterThan($m->expires_at));
        $this->assertTrue(DB::table('pt_events')->where('type', 'membership.renewal_due')->where('payload', 'like', '%reactivated_unpaid%')->exists());
    }

    public function test_natural_person_channel_skips_enterprise_threshold(): void
    {
        $calls = new \ArrayObject();
        $this->app->bind(\App\Modules\Core\Contracts\ApplicationGate::class, fn () => new class($calls) implements \App\Modules\Core\Contracts\ApplicationGate
        {
            public function __construct(private \ArrayObject $calls) {}

            public function check(int $subjectId, string $roleTypeCode, string $planCode, array $context): void
            {
                $this->calls->append($context['subject_type'] ?? null);
                throw new PartnerException('ELIGIBILITY_NOT_MET', 'blocked', 422);
            }
        });
        $plan = DB::table('pt_plans')->where('code', 'CHANNEL_STD')->first();
        $this->assertSame('TH_CHANNEL', $plan->threshold_code);
        $this->postJson('/api/v1/partner/memberships', ['role_type_code' => 'CHANNEL', 'plan_code' => 'CHANNEL_STD', 'subject_type' => 'NATURAL_PERSON', 'display_name' => '张三'], $this->gw(200, 77, 'member'))->assertStatus(201);
        $this->assertCount(0, $calls);
        $ev = DB::table('pt_events')->where('type', 'membership.applied')->orderByDesc('id')->first();
        $p = json_decode($ev->payload, true);
        $this->assertNull($p['threshold_code']);
        $this->assertTrue($p['threshold_skipped']);
        // 企业主体照常过门槛
        $this->postJson('/api/v1/partner/memberships', ['role_type_code' => 'CHANNEL', 'plan_code' => 'CHANNEL_STD'], $this->gw(100))->assertStatus(422);
        $this->assertCount(1, $calls);
    }
}
