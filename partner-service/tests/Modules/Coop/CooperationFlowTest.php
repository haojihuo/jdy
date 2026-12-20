<?php

namespace Tests\Modules\Coop;

use App\Modules\Coop\Services\CoopService;
use App\Modules\Coop\Support\Cfg;
use Illuminate\Support\Facades\DB;

/** 合作状态机：发起上限、非法迁移、跨企业隔离、拒绝冷却、待补充暂停计时、超时扣分事件（契约 §10.5、P3 §2） */
final class CooperationFlowTest extends CoopTestCase
{
    private function svc(): CoopService
    {
        return app(CoopService::class);
    }

    public function test_demand_to_more_than_three_partners_is_rejected(): void
    {
        foreach ([1, 2, 3, 4] as $sid) {
            $this->partner($sid);
        }
        $e = $this->expectCoop('VALIDATION_FAILED', fn () => $this->demand([1, 2, 3, 4]), 422);
        $this->assertArrayHasKey('partner_subject_ids', $e->data['errors']);
        $r = $this->demand([1, 2, 3]);
        $this->assertCount(3, $r['cooperations']);
        $this->assertCount(3, $this->events->of('coop.requested'));
    }

    public function test_company_pending_limit_is_ten(): void
    {
        foreach (range(1, 11) as $sid) {
            $this->partner($sid);
        }
        foreach (range(1, 10) as $sid) {
            $this->demand([$sid]);
        }
        $this->expectCoop('PARTNER_QUOTA_EXCEEDED', fn () => $this->demand([11]), 402);
        $this->assertSame(10, DB::table('pd_cooperations')->where('status', 'pending')->count());
    }

    public function test_member_cannot_create_demand(): void
    {
        $this->partner(1);
        $this->expectCoop('STAFF_FORBIDDEN', fn () => $this->svc()->createDemand($this->companyCtx(self::CO, 'member', self::CO_MEMBER), [
            'type_code' => 'system_build', 'budget_band' => '5k_20k', 'description' => str_repeat('描述', 15), 'partner_subject_ids' => [1],
        ]), 403);
    }

    public function test_unlisted_partner_cannot_be_requested(): void
    {
        $this->partner(1, null, ['CAP_RECEIVE_COLLAB'], false);
        $this->expectCoop('STATE_CONFLICT', fn () => $this->demand([1]), 409, 'PARTNER_NOT_LISTED');
    }

    public function test_illegal_transition_and_idempotent_repeat(): void
    {
        $this->partner(1);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        $this->svc()->partnerRespond($this->partnerCtx(1), $id, 'accept', []);
        $this->assertSame('accepted', DB::table('pd_cooperations')->find($id)->status);
        // 再次接受 / 拒绝：状态冲突，不重复发事件
        $this->expectCoop('STATE_CONFLICT', fn () => $this->svc()->partnerRespond($this->partnerCtx(1), $id, 'accept', []), 409);
        $this->expectCoop('STATE_CONFLICT', fn () => $this->svc()->partnerRespond($this->partnerCtx(1), $id, 'reject', ['reason_code' => 'busy']), 409);
        $this->assertCount(1, $this->events->of('coop.responded'));
        // 企业不能「确认」自己发起的申请
        $this->expectCoop('STATE_CONFLICT', fn () => $this->svc()->companyDecide($this->companyCtx(), $id, true, []), 409);
    }

    public function test_cross_company_isolation(): void
    {
        $this->partner(1);
        $this->partner(2);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        // 别的企业看不到
        $this->expectCoop('NOT_FOUND', fn () => $this->svc()->detailFor('company', 999, $id), 404);
        // 别的伙伴不能答复
        $this->expectCoop('NOT_FOUND', fn () => $this->svc()->partnerRespond($this->partnerCtx(2), $id, 'accept', []), 404);
        // 伙伴侧只有合作管理角色可以答复
        $cid = $this->partners->subjects[1]['company_id'];
        $memberCtx = new \App\Modules\Coop\Support\Ctx($cid, 77777, 'member', false);
        $this->expectCoop('STAFF_FORBIDDEN', fn () => $this->svc()->partnerRespond($memberCtx, $id, 'accept', []), 403);
    }

    public function test_reject_starts_cooldown(): void
    {
        $this->partner(1);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        $this->svc()->partnerRespond($this->partnerCtx(1), $id, 'reject', ['reason_code' => 'busy']);
        $this->assertCount(1, $this->events->of('coop.rejected'));
        $this->expectCoop('STATE_CONFLICT', fn () => $this->demand([1]), 409, 'COOLDOWN');
        $this->travel(Cfg::int('coop_reject_cooldown_days') + 1)->days();
        $this->assertCount(1, $this->demand([1])['cooperations']);
    }

    public function test_need_info_pauses_clock_and_supply_restarts_full_sla(): void
    {
        $this->partner(1);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        $this->svc()->partnerRespond($this->partnerCtx(1), $id, 'need_info', ['question' => '请说明设备数量和现场网络情况']);
        $c = DB::table('pd_cooperations')->find($id);
        $this->assertSame('need_info', $c->status);
        $this->assertNull($c->sla_due_at);
        // 暂停期间跑定时不会判超时
        $this->travel(3)->days();
        $this->svc()->tick();
        $this->assertCount(0, $this->events->of('coop.response_overdue'));
        $this->svc()->companySupply($this->companyCtx(), $id, ['content' => '约 200 台设备，现场有 4G']);
        $c = DB::table('pd_cooperations')->find($id);
        $this->assertSame('pending', $c->status);
        // 周四 10:00 起算 48 工作小时 → 下周一 10:00（跳过周末）
        $this->assertSame('2026-12-14 10:00:00', substr((string) $c->sla_due_at, 0, 19));
    }

    public function test_timeout_emits_penalty_events_once(): void
    {
        $this->partner(1);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        // 周一 10:00 + 48h → 周三 10:00 到期
        $this->travelTo(now()->addHours(48)->addMinute());
        $this->svc()->tick();
        $this->svc()->tick();
        $this->assertCount(1, $this->events->of('coop.response_overdue'));
        $this->assertSame('pending', DB::table('pd_cooperations')->find($id)->status);
        $this->travel(Cfg::int('overdue_to_expire_hours') + 1)->hours();
        $this->svc()->tick();
        $this->assertSame('expired', DB::table('pd_cooperations')->find($id)->status);
        $this->assertCount(1, $this->events->of('coop.request_expired'));
        $this->assertCount(1, $this->events->of('coop.response_timeout'));
        $this->assertNull(DB::table('pd_cooperations')->find($id)->active_key);
    }

    public function test_sla_override_from_entitlement(): void
    {
        $this->partner(1);
        $this->partners->ent[1]['p_collab_response_hours'] = 24;
        $r = $this->demand([1]);
        $this->assertSame('2026-12-08 10:00:00', substr($r['cooperations'][0]['sla_due_at'], 0, 19));
    }

    public function test_relations_and_end_flow(): void
    {
        $this->partner(1);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        $this->assertFalse((bool) $this->svc()->relation(self::CO, 1)['active']);
        $this->svc()->partnerRespond($this->partnerCtx(1), $id, 'accept', []);
        $this->assertTrue((bool) $this->svc()->relation(self::CO, 1)['active']);
        $this->assertCount(1, $this->events->of('coop.established'));
        $this->svc()->end($this->companyCtx(), 'company', $id, ['reason_code' => 'completed']);
        $this->assertSame('ended', DB::table('pd_cooperations')->find($id)->status);
        $this->assertCount(1, $this->events->of('coop.ending'));
        $this->assertCount(1, $this->events->of('coop.ended'));
        $this->assertFalse((bool) $this->svc()->relation(self::CO, 1)['active']);
    }
}
