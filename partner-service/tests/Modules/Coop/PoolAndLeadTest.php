<?php

namespace Tests\Modules\Coop;

use App\Modules\Coop\Services\NewLeadService;
use App\Modules\Coop\Services\PoolService;
use App\Modules\Coop\Support\Cfg;
use Illuminate\Support\Facades\DB;

/** 公海：领取额度 = min(套餐, 评分档)、每条 ≤ 3 家、72h 未跟进释放；新客线索：24h 未首次联系收回重分 + 事件 */
final class PoolAndLeadTest extends CoopTestCase
{
    private function lead(int $companyId = self::CO): int
    {
        return DB::table('pd_leads')->insertGetId(['type' => 'profile', 'company_id' => $companyId, 'status' => 'open', 'expire_at' => now()->addDays(90),
            'created_at' => now(), 'updated_at' => now()]);
    }

    private function poolPartner(int $sid, int $plan = 10): void
    {
        $this->partner($sid);
        $this->partners->ent[$sid]['p_pool_monthly_claims'] = $plan;
    }

    public function test_quota_is_min_of_plan_and_tier_cap(): void
    {
        $this->poolPartner(1, 50);
        $this->scores->set(1, 75, 'B');
        $q = app(PoolService::class)->quota(1);
        $this->assertSame(min(50, (int) Cfg::get('tier_monthly_claim_caps')['B']), $q['limit']);
        // 保护期内只看套餐
        $this->scores->set(1, 70, null, true);
        $this->assertSame(50, app(PoolService::class)->quota(1)['limit']);
        // D 档为 0
        $this->scores->set(1, 40, 'D');
        $this->assertSame(0, app(PoolService::class)->quota(1)['limit']);
    }

    public function test_monthly_claim_limit_enforced(): void
    {
        $this->poolPartner(1, 1);
        $a = $this->lead(601);
        $b = $this->lead(602);
        app(PoolService::class)->claim($this->partnerCtx(1), $a);
        $this->expectCoop('PARTNER_QUOTA_EXCEEDED', fn () => app(PoolService::class)->claim($this->partnerCtx(1), $b), 402);
    }

    public function test_at_most_three_claimers_per_lead(): void
    {
        foreach ([1, 2, 3, 4] as $sid) {
            $this->poolPartner($sid);
        }
        $id = $this->lead();
        foreach ([1, 2, 3] as $sid) {
            app(PoolService::class)->claim($this->partnerCtx($sid), $id);
        }
        $this->expectCoop('STATE_CONFLICT', fn () => app(PoolService::class)->claim($this->partnerCtx(4), $id), 409, 'LEAD_FULL');
        $this->expectCoop('DUPLICATE', fn () => app(PoolService::class)->claim($this->partnerCtx(1), $id));
        $this->assertSame(3, DB::table('pd_lead_claims')->where('lead_id', $id)->count());
        $this->assertSame('full', DB::table('pd_leads')->find($id)->status);
    }

    public function test_unfollowed_claim_released_after_72h_with_event(): void
    {
        $this->poolPartner(1);
        $id = $this->lead();
        app(PoolService::class)->claim($this->partnerCtx(1), $id);
        $this->travel(Cfg::int('pool_followup_hours') + 1)->hours();
        app(PoolService::class)->tick();
        $this->assertSame('released', DB::table('pd_lead_claims')->where('lead_id', $id)->value('status'));
        $this->assertCount(1, $this->events->of('lead.claim_unfollowed'));
    }

    public function test_pool_list_is_desensitised(): void
    {
        $this->poolPartner(1);
        $this->lead();
        $r = app(PoolService::class)->listFor($this->partnerCtx(1), []);
        $json = json_encode($r['items'], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('杭州某某精密制造有限公司', $json);
        $this->assertStringNotContainsString('13800000000', $json);
    }

    public function test_new_lead_first_contact_timeout_reassigns_and_emits_penalty(): void
    {
        Cfg::set(['nc_mode' => 'partner']);
        $this->poolPartner(1);
        $this->poolPartner(2);
        $leadId = DB::table('pd_nc_leads')->insertGetId(['company_id' => self::CO, 'company_name' => '杭州某某精密制造有限公司', 'contact_mobile' => '13800000000',
            'region' => '浙江省杭州市', 'stage' => 'partner', 'status' => 'unassigned', 'stage_started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $svc = app(NewLeadService::class);
        $aid = $svc->assign($leadId);
        $first = DB::table('pd_nc_assignments')->find($aid);
        $this->assertSame('partner', $first->assignee_type);
        $this->travel(Cfg::int('nc_first_contact_hours') + 1)->hours();
        $svc->tick();
        $this->assertSame('recalled', DB::table('pd_nc_assignments')->find($aid)->status);
        $ev = $this->events->of('lead.first_contact_overdue');
        $this->assertCount(1, $ev);
        $this->assertSame((int) $first->subject_id, $ev[0]['partner_id']);
        // 重分给另一家（之前分过的排除）
        $next = DB::table('pd_nc_leads')->find($leadId);
        $this->assertNotNull($next->current_assignment_id);
        $this->assertNotSame((int) $first->subject_id, (int) DB::table('pd_nc_assignments')->find($next->current_assignment_id)->subject_id);
    }

    public function test_new_lead_first_followup_stops_timeout(): void
    {
        Cfg::set(['nc_mode' => 'partner']);
        $this->poolPartner(1);
        $leadId = DB::table('pd_nc_leads')->insertGetId(['company_id' => self::CO, 'company_name' => '杭州某某精密制造有限公司', 'stage' => 'partner',
            'status' => 'unassigned', 'stage_started_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $svc = app(NewLeadService::class);
        $aid = $svc->assign($leadId);
        $svc->followup($leadId, 'partner', 10011, 1, 'phone', '已电话沟通，约下周演示');
        $this->travel(2)->days();
        $svc->tick();
        $this->assertCount(0, $this->events->of('lead.first_contact_overdue'));
        $this->assertSame('contacted', DB::table('pd_nc_assignments')->find($aid)->status);
    }
}
