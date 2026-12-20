<?php

namespace Tests\Modules\Coop;

use Illuminate\Support\Facades\DB;

/** 路由层权限（契约 §10.5）：缺网关口令、非平台管理员访问平台端、成员越权、内部接口口令 */
final class HttpPermissionTest extends CoopTestCase
{
    public function test_missing_gateway_token_is_rejected(): void
    {
        $res = $this->getJson('/api/v1/partner/coop/directory/partners', ['X-Company-Id' => (string) self::CO, 'X-User-Id' => (string) self::CO_ADMIN]);
        $this->assertContains($res->status(), [401, 403]);
    }

    public function test_admin_routes_require_platform_admin(): void
    {
        $this->getJson('/api/v1/partner/admin/coop/config', $this->gatewayHeaders(self::CO, self::CO_ADMIN))->assertStatus(403);
        $this->getJson('/api/v1/partner/admin/coop/config', $this->gatewayHeaders(1, 11, 'super_admin', true))->assertOk()->assertJsonPath('code', 'OK');
    }

    public function test_member_cannot_create_demand_over_http(): void
    {
        $this->partner(1);
        $res = $this->postJson('/api/v1/partner/coop/demands', ['type_code' => 'system_build', 'budget_band' => '5k_20k',
            'description' => str_repeat('需要搭建巡检系统，', 5), 'partner_subject_ids' => [1]], $this->gatewayHeaders(self::CO, self::CO_MEMBER, 'member'));
        $res->assertStatus(403)->assertJsonPath('code', 'STAFF_FORBIDDEN');
        $this->assertSame(0, DB::table('pd_demands')->count());
    }

    public function test_non_partner_cannot_use_partner_routes(): void
    {
        $this->getJson('/api/v1/partner/coop/partner/cooperations', $this->gatewayHeaders(self::CO, self::CO_ADMIN))->assertStatus(404)->assertJsonPath('code', 'PARTNER_NOT_FOUND');
    }

    public function test_internal_relations_requires_internal_token(): void
    {
        $this->getJson('/api/v1/internal/partner/relations?company_id=500&partner_subject_id=1')->assertStatus(403);
        $this->getJson('/api/v1/internal/partner/relations?company_id=500&partner_subject_id=1', ['X-Partner-Internal-Token' => 'test-internal-token'])
            ->assertOk()->assertJsonPath('data.active', false);
    }

    public function test_illegal_transition_over_http_returns_409(): void
    {
        $this->partner(1);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        $cid = $this->partners->subjects[1]['company_id'];
        $h = $this->gatewayHeaders($cid, $cid * 10 + 1);
        $this->postJson("/api/v1/partner/coop/partner/cooperations/{$id}/accept", [], $h)->assertOk();
        $this->postJson("/api/v1/partner/coop/partner/cooperations/{$id}/reject", ['reason_code' => 'busy'], $h)->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
    }
}
