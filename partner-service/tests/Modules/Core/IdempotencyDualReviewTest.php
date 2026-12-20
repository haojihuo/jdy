<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Events\PartnerEvent;
use App\Modules\Core\Events\PartnerEvents;
use Illuminate\Support\Facades\DB;

/** 幂等（事件、billing 回调、重复申请）与双人审核 */
class IdempotencyDualReviewTest extends CoreTestCase
{
    public function test_event_ingest_is_idempotent_and_dispatched(): void
    {
        $seen = [];
        PartnerEvents::on('coop.*', function (PartnerEvent $e) use (&$seen) {
            $seen[] = $e->uid;
        });
        $body = ['event_uid' => 'u-1', 'type' => 'coop.request_created', 'payload' => ['a' => 1]];
        $this->postJson('/api/v1/internal/partner/events', $body, $this->internal())->assertOk()->assertJsonPath('data.items.0.status', 'ACCEPTED');
        $this->postJson('/api/v1/internal/partner/events', $body, $this->internal())->assertOk()->assertJsonPath('data.items.0.status', 'DUPLICATE');
        $this->postJson('/api/v1/internal/partner/events', ['events' => [$body, ['event_uid' => 'u-2', 'type' => 'BAD TYPE']]], $this->internal())
            ->assertOk()->assertJsonPath('data.items.0.status', 'DUPLICATE')->assertJsonPath('data.items.1.status', 'INVALID');
        $this->assertSame(['u-1'], $seen);
        $this->assertSame(1, DB::table('pt_events')->where('event_uid', 'u-1')->count());
        $this->assertSame('DISPATCHED', DB::table('pt_events')->where('event_uid', 'u-1')->value('status'));
    }

    public function test_failed_listener_is_recorded_and_retried(): void
    {
        $fail = true;
        PartnerEvents::on('x.boom', function () use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('listener down');
            }
        });
        PartnerEvents::emit('x.boom', [], 'boom-1');
        $this->assertSame('FAILED', DB::table('pt_events')->where('event_uid', 'boom-1')->value('status'));
        $fail = false;
        DB::table('pt_events')->where('event_uid', 'boom-1')->update(['dispatched_at' => now()->subHour()]);
        $this->artisan('partner:events-retry')->assertSuccessful();
        $this->assertSame('DISPATCHED', DB::table('pt_events')->where('event_uid', 'boom-1')->value('status'));
    }

    public function test_billing_callback_fulfils_once(): void
    {
        $sid = $this->lifecycle()->ensureSubject(100, null, 'ENTERPRISE', 'x');
        $mid = $this->lifecycle()->createApplication($sid, 'SW_SP', 'SW_CERT', ['invited' => true]);
        $order = $this->lifecycle()->feeOrder($mid, 10);
        $orderNo = $order['order_no'];
        $seen = 0;
        PartnerEvents::on('billing.order_paid', function () use (&$seen) {
            $seen++;
        });
        $cb = ['order_no' => $orderNo, 'status' => 'PAID', 'type' => 'PARTNER_FEE', 'ref_type' => 'PT_MEMBERSHIP', 'ref_id' => (string) $mid, 'paid_at' => now()->toDateTimeString()];
        $this->billingCallback($cb)->assertOk();
        $this->billingCallback($cb)->assertOk();
        $this->assertSame(1, DB::table('pt_membership_periods')->where('membership_id', $mid)->where('order_no', $orderNo)->count());
        $this->assertSame(1, $seen);
        // 付款后才能开通，开通不再要求豁免
        $this->lifecycle()->activate($mid, []);
        $this->assertSame('ACTIVE', DB::table('pt_memberships')->where('id', $mid)->value('status'));
    }

    public function test_duplicate_application_is_rejected(): void
    {
        $body = ['role_type_code' => 'SW_SP', 'plan_code' => 'SW_STD'];
        $this->postJson('/api/v1/partner/memberships', $body, $this->gw(100))->assertStatus(201);
        $this->postJson('/api/v1/partner/memberships', $body, $this->gw(100))->assertStatus(409)->assertJsonPath('code', 'DUPLICATE');
        $this->assertSame(1, DB::table('pt_memberships')->count());
    }

    public function test_activity_ping_unique_per_day(): void
    {
        $b = ['company_id' => 100, 'user_id' => 10];
        $this->postJson('/api/v1/internal/partner/activity', $b, $this->internal())->assertOk()->assertJsonPath('data.recorded', true);
        $this->postJson('/api/v1/internal/partner/activity', $b, $this->internal())->assertOk()->assertJsonPath('data.recorded', false);
        $this->postJson('/api/v1/internal/partner/activity', $b + ['day' => now()->addDays(3)->toDateString()], $this->internal())->assertStatus(422);
        $this->assertSame(1, DB::table('pt_activity_days')->count());
    }

    public function test_force_exit_needs_second_admin(): void
    {
        $mid = $this->activeMembership(100);
        $res = $this->postJson("/api/v1/partner/admin/memberships/{$mid}/force-exit", ['reason' => '严重违规'], $this->admin(900))->assertStatus(202);
        $reqId = $res->json('data.admin_request_id');
        $this->assertSame('ACTIVE', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        // 同一对象不能重复发起
        $this->postJson("/api/v1/partner/admin/memberships/{$mid}/force-exit", ['reason' => '再来'], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'DUPLICATE');
        // 发起人自己审批 → 拒绝
        $this->postJson("/api/v1/partner/admin/admin-requests/{$reqId}/approve", [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame('ACTIVE', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        // 非平台管理员不能审批
        $this->postJson("/api/v1/partner/admin/admin-requests/{$reqId}/approve", [], $this->gw(100))->assertStatus(403);
        $this->postJson("/api/v1/partner/admin/admin-requests/{$reqId}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'EXECUTED');
        // 没有模块登记在途义务 → 前三步结算做完直接 EXITED
        $this->assertSame('EXITED', DB::table('pt_memberships')->where('id', $mid)->value('status'));
        $this->assertSame('FORCED', DB::table('pt_memberships')->where('id', $mid)->value('exit_reason_type'));
        $this->assertTrue(DB::table('pt_audit_logs')->where('action', 'dual_review.approve')->exists());
        // 已执行的单子不能再批
        $this->postJson("/api/v1/partner/admin/admin-requests/{$reqId}/approve", [], $this->admin(902))->assertStatus(409);
    }

    public function test_expel_blacklists_subject_and_unflag_needs_review(): void
    {
        $mid = $this->activeMembership(100);
        $reqId = $this->postJson("/api/v1/partner/admin/memberships/{$mid}/force-exit", ['reason' => '欺诈', 'expel' => true], $this->admin(900))->json('data.admin_request_id');
        $this->postJson("/api/v1/partner/admin/admin-requests/{$reqId}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame('BLACKLISTED', DB::table('pt_subjects')->where('company_id', 100)->value('status'));
        $this->postJson('/api/v1/partner/memberships', ['role_type_code' => 'CHANNEL', 'plan_code' => 'CHANNEL_STD'], $this->gw(100))->assertStatus(403)->assertJsonPath('code', 'SUBJECT_BLACKLISTED');
        // 解除 EXPELLED 也要双人
        $this->postJson("/api/v1/partner/admin/memberships/{$mid}/flags", ['flag' => 'EXPELLED', 'on' => false, 'reason' => '误判'], $this->admin(900))->assertStatus(202);
        // 普通标记单人即可，且写审计
        $this->postJson("/api/v1/partner/admin/memberships/{$mid}/flags", ['flag' => 'OUTREACH_BLOCKED', 'on' => true, 'reason' => '骚扰'], $this->admin(900))->assertOk();
        $this->assertTrue(DB::table('pt_audit_logs')->where('action', 'membership.flag')->exists());
    }
}
