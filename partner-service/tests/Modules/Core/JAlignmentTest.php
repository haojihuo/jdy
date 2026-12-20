<?php

namespace Tests\Modules\Core;

use Illuminate\Support\Facades\DB;

/** J 前端假设的接口形状（product/partner-handoff/J.md） */
class JAlignmentTest extends CoreTestCase
{
    public function test_wallets_topup_and_penalties(): void
    {
        $this->activeMembership(100, 'SW_SP', 'SW_CERT');
        $w = $this->getJson('/api/v1/partner/wallets', $this->gw(100))->assertOk()->json('data.items');
        $dep = collect($w)->firstWhere('code', 'DEPOSIT');
        $this->assertSame(500000, $dep['required_cents']);
        $this->postJson('/api/v1/partner/wallets/PREPAID/topup', ['amount_cents' => 5000, 'purpose' => 'RECHARGE'], $this->gw(100))->assertStatus(422);
        $this->postJson('/api/v1/partner/wallets/DEPOSIT/topup', ['amount_cents' => 5000, 'purpose' => 'SHORTFALL'], $this->gw(100))->assertOk()->assertJsonStructure(['data' => ['order_no']]);
        $this->getJson('/api/v1/partner/wallets/penalties', $this->gw(100))->assertOk()->assertJsonPath('data.items', []);
    }

    public function test_team_put_and_delete_by_user(): void
    {
        $this->activeMembership(100);
        $this->putJson('/api/v1/partner/team/55', ['roles' => ['COOP_MANAGER', 'DELEGATE_STAFF']], $this->gw(100))->assertOk();
        $m = collect($this->getJson('/api/v1/partner/team', $this->gw(100))->json('data.members'))->firstWhere('user_id', 55);
        $this->assertSame(['COOP_MANAGER', 'DELEGATE_STAFF'], $m['roles']);
        $this->assertFalse($m['locked']);
        // 合作经理不能指派财务
        $this->putJson('/api/v1/partner/team/56', ['roles' => ['FINANCE']], $this->gw(100, 55, 'member'))->assertStatus(403);
        $this->putJson('/api/v1/partner/team/55', ['roles' => ['COOP_MANAGER']], $this->gw(100))->assertOk();
        $this->assertSame(1, DB::table('pt_company_staff')->where('user_id', 55)->count());
        $this->deleteJson('/api/v1/partner/team/55', [], $this->gw(100))->assertOk();
        $this->assertSame(0, DB::table('pt_company_staff')->where('user_id', 55)->count());
    }

    public function test_reviews_alias_and_review_payload(): void
    {
        $mid = $this->activeMembership(100);
        $this->postJson("/api/v1/partner/admin/memberships/{$mid}/freeze", ['reason' => '核查'], $this->admin())->assertOk();
        $r = $this->postJson("/api/v1/partner/admin/memberships/{$mid}/unfreeze", ['reason' => '核查完毕'], $this->admin(900))->assertStatus(202);
        $this->assertSame('UNFLAG', $r->json('data.review.action'));
        $id = $r->json('data.review.id');
        $this->getJson('/api/v1/partner/admin/reviews', $this->admin())->assertOk()->assertJsonPath('data.items.0.id', $id);
        $this->postJson("/api/v1/partner/admin/reviews/{$id}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.review.status', 'EXECUTED');
        $this->assertNotContains('PLATFORM_FROZEN', json_decode(DB::table('pt_memberships')->where('id', $mid)->value('hold_flags'), true));
    }

    public function test_reports_and_misc(): void
    {
        $mid = $this->activeMembership(100);
        $this->getJson('/api/v1/partner/admin/reports/funnel', $this->admin())->assertOk()->assertJsonStructure(['data' => ['kpis', 'columns', 'rows']]);
        $this->getJson('/api/v1/partner/admin/reports/zz_unregistered', $this->admin())->assertOk()->assertJsonPath('data.pending', true); // 没人注册的 kind 返回 pending 占位（coop/delegation 已被 D/G 注册）
        $this->getJson('/api/v1/partner/admin/reports/funnel', $this->gw(100))->assertStatus(403);
        $this->getJson("/api/v1/partner/memberships/{$mid}/events", $this->gw(100))->assertOk()->assertJsonStructure(['data' => ['items', 'total']]);
        $this->getJson('/api/v1/partner/gifts', $this->gw(100))->assertOk();
        $rt = (int) DB::table('pt_role_types')->where('code', 'SW_SP')->value('id');
        $this->getJson("/api/v1/partner/admin/role-types/{$rt}/publish-impact", $this->admin())->assertOk()->assertJsonPath('data.removed', []);
        $plan = $this->getJson('/api/v1/partner/admin/plans/'.DB::table('pt_plans')->where('code', 'SW_CERT')->value('id'), $this->admin())->assertOk();
        $this->assertSame('SW_CERT_JOIN', $plan->json('data.flows.onboarding'));
        $this->assertSame('TH_SW_CERT', $plan->json('data.threshold_set_code'));
    }
}
