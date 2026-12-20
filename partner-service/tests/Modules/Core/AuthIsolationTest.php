<?php

namespace Tests\Modules\Core;

use Illuminate\Support\Facades\DB;

/** 契约 §10.5：权限（无令牌 403、非平台管理员 403、成员越权 403）与跨企业隔离 */
class AuthIsolationTest extends CoreTestCase
{
    public function test_no_gateway_token_is_403(): void
    {
        $this->getJson('/api/v1/partner/me')->assertStatus(403)->assertJsonPath('code', 'PARTNER_FORBIDDEN');
        $h = $this->gw(100);
        $h['X-Partner-Gateway-Token'] = 'wrong';
        $this->getJson('/api/v1/partner/me', $h)->assertStatus(403)->assertJsonPath('code', 'PARTNER_FORBIDDEN');
    }

    public function test_missing_company_or_user_is_401(): void
    {
        $h = $this->gw(100);
        unset($h['X-Company-Id']);
        $this->getJson('/api/v1/partner/me', $h)->assertStatus(401)->assertJsonPath('code', 'MISSING_AUTH_CONTEXT');
    }

    public function test_internal_routes_need_internal_token(): void
    {
        $this->postJson('/api/v1/internal/partner/events', ['event_uid' => 'x1', 'type' => 'a.b'])->assertStatus(403);
        // 网关令牌不能当内部令牌用
        $this->postJson('/api/v1/internal/partner/events', ['event_uid' => 'x1', 'type' => 'a.b'], $this->gw(100))->assertStatus(403);
        $this->postJson('/api/v1/internal/partner/events', ['event_uid' => 'x1', 'type' => 'abc.created'], $this->internal())->assertOk();
    }

    public function test_admin_routes_need_platform_admin(): void
    {
        $this->getJson('/api/v1/partner/admin/plans', $this->gw(100))->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ONLY');
        $this->getJson('/api/v1/partner/admin/subjects', $this->gw(100, 10, 'super_admin', false))->assertStatus(403);
        $this->getJson('/api/v1/partner/admin/plans', $this->admin())->assertOk()->assertJsonPath('code', 'OK');
        $this->getJson('/api/v1/partner/admin/capabilities', $this->admin())->assertOk()->assertJsonCount(24, 'data.items');
    }

    public function test_member_without_team_role_cannot_operate(): void
    {
        $mid = $this->activeMembership(100);
        // 普通成员：不是超管、也不在 pt_company_staff 里
        $this->getJson("/api/v1/partner/memberships/{$mid}", $this->gw(100, 55, 'member'))->assertStatus(403)->assertJsonPath('code', 'STAFF_FORBIDDEN');
        $this->postJson("/api/v1/partner/memberships/{$mid}/exit", ['reason' => 'x'], $this->gw(100, 55, 'member'))->assertStatus(403);
        $this->postJson('/api/v1/partner/team', ['user_id' => 55, 'role' => 'PARTNER_ADMIN'], $this->gw(100, 55, 'member'))->assertStatus(403);
        // 超管把他设成合作经理后：能看，但退出（只有超管）仍然 403
        $this->postJson('/api/v1/partner/team', ['user_id' => 55, 'role' => 'COOP_MANAGER'], $this->gw(100, 10))->assertStatus(201);
        $this->getJson("/api/v1/partner/memberships/{$mid}", $this->gw(100, 55, 'member'))->assertOk();
        $this->postJson("/api/v1/partner/memberships/{$mid}/exit", ['reason' => 'x'], $this->gw(100, 55, 'member'))->assertStatus(403);
        $this->postJson("/api/v1/partner/memberships/{$mid}/renew", [], $this->gw(100, 55, 'member'))->assertStatus(403);
    }

    public function test_only_super_admin_may_apply(): void
    {
        $this->postJson('/api/v1/partner/memberships', ['role_type_code' => 'SW_SP', 'plan_code' => 'SW_STD'], $this->gw(200, 20, 'admin'))
            ->assertStatus(403)->assertJsonPath('code', 'STAFF_FORBIDDEN');
        $this->postJson('/api/v1/partner/memberships', ['role_type_code' => 'SW_SP', 'plan_code' => 'SW_STD'], $this->gw(200, 20))
            ->assertStatus(201)->assertJsonPath('data.membership.status', 'APPLYING');
    }

    public function test_cross_company_is_404(): void
    {
        $a = $this->activeMembership(100);
        $this->activeMembership(200);
        $this->getJson("/api/v1/partner/memberships/{$a}", $this->gw(200))->assertStatus(404);
        $this->postJson("/api/v1/partner/memberships/{$a}/exit", ['reason' => 'x'], $this->gw(200))->assertStatus(404);
        $this->postJson("/api/v1/partner/memberships/{$a}/renew", [], $this->gw(200))->assertStatus(404);
        $this->getJson("/api/v1/partner/memberships/{$a}/gifts", $this->gw(200))->assertStatus(404);
        // 列表只看到自己的
        $items = $this->getJson('/api/v1/partner/memberships', $this->gw(200))->assertOk()->json('data.items');
        $this->assertCount(1, $items);
        $this->assertNotSame($a, $items[0]['id']);
        // 内部接口带错企业也拒绝
        $this->postJson('/api/v1/internal/partner/check', ['membership_id' => $a, 'company_id' => 200, 'capability' => 'CAP_CONSOLE'], $this->internal())->assertStatus(404);
    }

    public function test_platform_company_cannot_apply(): void
    {
        $this->postJson('/api/v1/partner/memberships', ['role_type_code' => 'SW_SP', 'plan_code' => 'SW_STD'], $this->gw(1, 10))->assertStatus(403)->assertJsonPath('code', 'SUBJECT_NOT_ALLOWED');
        $this->assertSame(0, DB::table('pt_memberships')->count());
    }

    public function test_hw_role_is_not_open_for_application(): void
    {
        $this->postJson('/api/v1/partner/memberships', ['role_type_code' => 'HW_SP', 'plan_code' => 'HW_STD'], $this->gw(300, 30))->assertStatus(403)->assertJsonPath('code', 'ROLE_NOT_APPLICABLE');
    }

    public function test_response_envelope(): void
    {
        $this->getJson('/api/v1/partner/role-types', $this->gw(100))->assertOk()->assertJsonStructure(['code', 'message', 'data']);
        $this->postJson('/api/v1/partner/memberships', [], $this->gw(100))->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }
}
