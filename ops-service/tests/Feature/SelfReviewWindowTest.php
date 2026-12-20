<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 临时放开「不能复核自己提交的员工角色调整」：只认截止时间，过点自动恢复 */
class SelfReviewWindowTest extends TestCase
{
    private int $mate;

    private array $h;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeStaff(1, ['super_admin'], 'active', true);
        $this->mate = $this->makeStaff(2, [], 'active', false);
        $this->h = $this->gw(1, 'super_admin') + $this->stepUp(1, 'super_admin');
    }

    private function grant(string $role): int
    {
        return (int) $this->postJson('/api/v1/ops/staff/'.$this->mate.'/roles', ['role_ids' => [$this->roleId($role)]], $this->h)->assertSuccessful()->json('data.id');
    }

    public function test_open_window_lets_requester_approve_staff_roles_and_audits(): void
    {
        $id = $this->grant('auditor');
        $url = "/api/v1/ops/roles/changes/$id/approve";
        $this->postJson($url, [], $this->h)->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');

        config(['ops.self_review_until' => now()->addDays(7)->toIso8601String()]);
        $item = $this->getJson('/api/v1/ops/roles/changes?status=pending', $this->gw(1, 'super_admin'))->assertOk()->json('data.items.0');
        $this->assertTrue($item['self_review_waived']);
        $this->assertFalse($item['requested_by_me']);
        $this->assertTrue($item['actions']['approve']);
        $this->assertStringContainsString('双人复核临时关闭至', $item['summary']);
        $this->postJson($url, [], $this->gw(1, 'super_admin'))->assertStatus(428); // 二次验证照旧
        $this->postJson($url, [], $this->h)->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertSame([$this->roleId('auditor')], DB::table('ops_staff_roles')->where('staff_id', $this->mate)->pluck('role_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_expired_malformed_or_too_long_window_is_ignored(): void
    {
        $id = $this->grant('auditor');
        foreach ([now()->subMinute()->toIso8601String(), now()->addDays(30)->toIso8601String(), '2026-12-21', 'tomorrow', 'on', ''] as $v) {
            config(['ops.self_review_until' => $v]);
            $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $this->h)->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        }
        // 到点自动恢复
        config(['ops.self_review_until' => now()->addSeconds(60)->toIso8601String()]);
        $this->assertTrue($this->getJson('/api/v1/ops/roles/changes?status=pending', $this->gw(1, 'super_admin'))->json('data.items.0.actions.approve'));
        $this->travel(61)->seconds();
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $this->h)->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
    }

    public function test_role_definition_changes_still_need_second_person(): void
    {
        config(['ops.self_review_until' => now()->addDays(7)->toIso8601String()]);
        $id = $this->postJson('/api/v1/ops/roles', ['name' => '客服组长', 'permissions' => ['ops:customer:center:view']], $this->h)->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $this->h)->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
    }

    /** RT1：只记了账号、没记员工身份的旧单子认不出提交人，别人也不能通过（可以拒绝）；放开期内和以前一样 */
    public function test_old_ticket_without_staff_id_cannot_be_approved(): void
    {
        $this->makeStaff(3, ['super_admin'], 'active', true);
        $h = $this->gw(3, 'super_admin') + $this->stepUp(3, 'super_admin');
        $id = $this->grant('auditor');
        DB::table('ops_role_changes')->where('id', $id)->update(['requested_by_staff_id' => null]);
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $h)->assertStatus(409)->assertJsonPath('code', 'REQUESTER_NOT_REGISTERED');
        config(['ops.self_review_until' => now()->addDays(7)->toIso8601String()]);
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $h)->assertOk();
    }
}
