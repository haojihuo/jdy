<?php

namespace Tests\Modules\Flow;

use Illuminate\Support\Facades\DB;

/** 服务商体系 V2 · N1：免费入驻 PARTNER_JOIN（填资料 → 签协议 → 平台审核），不缴费，开通即基础合作伙伴、长期有效 */
class PartnerJoinFlowTest extends FlowTestCase
{
    public function test_free_join_flow_activates_basic_partner_without_payment(): void
    {
        $this->fillAgreements();
        $r = $this->co('POST', 'memberships', ['role_type_code' => 'PARTNER', 'plan_code' => 'PT_BASIC'])->assertStatus(201);
        $mid = (int) $r->json('data.membership.id');
        $i = DB::table('pf_instances')->where('membership_id', $mid)->first();
        $this->assertSame('PARTNER_JOIN', $i->flow_code);
        $no = $i->instance_no;

        $this->assertSame('profile', $this->currentRun($no)->node_id);
        $this->submitCurrent($no, ['values' => ['industries' => ['制造业'], 'regions' => '杭州', 'team_size' => 5, 'promotion_plan' => '本地制造业']])->assertOk();
        $this->assertSame('agree', $this->currentRun($no)->node_id);
        DB::table('pf_node_runs')->where('id', $this->currentRun($no)->id)->update(['entered_at' => now()->subMinute()]);
        $this->submitCurrent($no, ['checked' => ['truthful'], 'agreement_accepted' => true])->assertOk();
        $this->assertSame('review', $this->currentRun($no)->node_id);
        $this->assertSame('ONBOARDING', $this->mstatus($mid));
        $this->review($no)->assertOk();

        $this->assertSame('approved', $this->inst($no)->status);
        $m = DB::table('pt_memberships')->where('id', $mid)->first();
        $this->assertSame(['ACTIVE', 'PT_BASIC'], [$m->status, $m->plan_code]);
        $this->assertNull($m->expires_at);
        $this->assertSame('BASIC', DB::table('pt_partner_tiers')->where('subject_id', $m->subject_id)->value('tier_code'));
        $this->assertSame([], array_filter($this->billingCalls ?? [], fn ($c) => str_contains((string) ($c['path'] ?? ''), '/orders')));
        $this->assertSame(0, DB::table('pt_billing_orders')->count());
    }

    public function test_legacy_roles_cannot_be_applied_after_retire(): void
    {
        // 生产种子再跑一次：夹具里的旧角色被下线
        $this->seed(\Database\Seeders\CoreSeeder::class);
        $this->co('POST', 'memberships', ['role_type_code' => 'SW_SP', 'plan_code' => 'SW_CERT'])->assertStatus(422);
        $this->assertSame(0, DB::table('pt_memberships')->where('role_type_code', 'SW_SP')->count());
    }
}
