<?php

namespace Tests\Modules\Flow;

/** 契约 §10 通用：无令牌、非平台、成员越权、跨企业 */
class AccessTest extends FlowTestCase
{
    public function test_no_gateway_token_is_403(): void
    {
        $this->getJson('/api/v1/partner/flow/applications', ['X-Company-Id' => '1001', 'X-User-Id' => '10'])->assertStatus(403);
        $this->postJson('/api/v1/internal/partner/flows/start', [])->assertStatus(403);
    }

    public function test_non_platform_admin_routes_are_403(): void
    {
        $this->json('GET', '/api/v1/partner/admin/flow/flows', [], $this->gw(self::CO))->assertStatus(403);
        $this->json('GET', '/api/v1/partner/admin/flow/tasks', [], $this->gw(self::CO))->assertStatus(403);
        $this->adm('GET', 'flows')->assertOk()->assertJsonStructure(['data' => [['code', 'name', 'purpose', 'status']]]);
        $this->adm('GET', 'condition-sets')->assertOk()->assertJsonStructure(['data' => [['code', 'name', 'purpose', 'status']]]);
    }

    public function test_member_cannot_operate_application(): void
    {
        [, $i] = $this->apply();
        $run = $this->currentRun($i->instance_no);
        $this->co('GET', "flow/applications/{$i->instance_no}", [], self::CO, 11, 'employee')->assertStatus(403)->assertJsonPath('code', 'STAFF_FORBIDDEN');
        $this->co('POST', "flow/applications/{$i->instance_no}/nodes/{$run->id}/submit", ['data' => $this->profileData(), 'rev' => 0], self::CO, 11, 'employee')->assertStatus(403);
        $this->co('POST', "flow/applications/{$i->instance_no}/withdraw", [], self::CO, 11, 'employee')->assertStatus(403);
        $this->co('POST', 'flow/applications', ['purpose' => 'reactivate', 'role_type_code' => 'SW_SP'], self::CO, 11, 'employee')->assertStatus(403);
    }

    public function test_cross_company_isolation(): void
    {
        [, $i] = $this->apply();
        $run = $this->currentRun($i->instance_no);
        $this->co('GET', "flow/applications/{$i->instance_no}", [], self::OTHER)->assertStatus(404);
        $this->co('POST', "flow/applications/{$i->instance_no}/nodes/{$run->id}/submit", ['data' => $this->profileData(), 'rev' => 0], self::OTHER)->assertStatus(404);
        $this->co('POST', "flow/applications/{$i->instance_no}/withdraw", [], self::OTHER)->assertStatus(404);
        $this->co('GET', 'flow/applications', [], self::OTHER)->assertOk()->assertJsonPath('data.total', 0);
        $this->co('GET', 'flow/by-membership/'.$i->membership_id, [], self::OTHER)->assertStatus(404);
    }

    public function test_onboard_purpose_must_go_through_core(): void
    {
        $this->co('POST', 'flow/applications', ['purpose' => 'onboard', 'role_type_code' => 'SW_SP', 'plan_code' => 'SW_CERT'])
            ->assertStatus(409)->assertJsonPath('code', 'USE_MEMBERSHIP_API');
    }

    public function test_illegal_transition_is_409(): void
    {
        [, $i] = $this->apply();
        $this->co('POST', "flow/applications/{$i->instance_no}/withdraw")->assertOk();
        $this->co('POST', "flow/applications/{$i->instance_no}/withdraw")->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
    }

    public function test_internal_eligibility(): void
    {
        $this->json('GET', '/api/v1/internal/partner/flows/eligibility?company_id=1001&role_type_code=SW_SP&plan_code=SW_CERT', [], $this->internal())
            ->assertOk()->assertJsonPath('data.passed', true);
    }
}
