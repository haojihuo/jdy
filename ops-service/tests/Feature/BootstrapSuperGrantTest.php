<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * FD8 F2（E10 P1-4）：只有一位在职超管时，界面上产生第二位超管的「首位超管引导」。
 * 规则：唯一的超管提交「授予超级管理员」（要 2FA）→ 另一位在职员工（可以是被授予人本人；必须已开 2FA 并验证）确认。
 * 提交人自己仍不能通过；有了第二位超管之后放宽失效。
 */
class BootstrapSuperGrantTest extends TestCase
{
    public function test_single_super_can_get_a_second_super_without_db_edits(): void
    {
        $this->makeStaff(1, ['super_admin'], 'active', true);
        $a = $this->makeStaff(51, [], 'active', true);       // 被授予人，已开 2FA
        $this->makeStaff(52, [], 'active', false);            // 另一位员工，没开 2FA
        $super = $this->roleId('super_admin');
        $h1 = $this->gw(1, 'super_admin') + $this->stepUp(1, 'super_admin');

        $me = $this->getJson('/api/v1/ops/me', $this->gw(1, 'super_admin'))->assertOk();
        $me->assertJsonPath('data.bootstrap.single_super', true)->assertJsonPath('data.bootstrap.pending_super_grants', 0);

        $id = $this->postJson("/api/v1/ops/staff/$a/roles", ['role_ids' => [$super], 'note' => '第二位超管'], $h1)->assertStatus(201)->json('data.id');
        // 提交人不能自己通过
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $h1)->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');

        // 没有任何权限点的员工也能在「待复核」里看到这张单（只看到引导单）
        $this->getJson('/api/v1/ops/me', $this->gw(51))->assertJsonPath('data.bootstrap.pending_super_grants', 1);
        $list = $this->getJson('/api/v1/ops/roles/changes?status=pending', $this->gw(51))->assertOk();
        $list->assertJsonPath('data.items.0.id', $id)->assertJsonPath('data.items.0.actions.approve', true)
            ->assertJsonPath('data.items.0.meta.bootstrap_super_grant', true);

        // 没开 2FA 的员工：要先开
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $this->gw(52))->assertStatus(428);
        // 没验证 2FA 的不行
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $this->gw(51))->assertStatus(428);
        // 被授予人本人（2FA 验证过）确认 → 生效
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", ['note' => '本人确认'], $this->gw(51) + $this->stepUp(51))
            ->assertOk()->assertJsonPath('data.status', 'approved');
        $this->assertTrue(DB::table('ops_staff_roles')->where('staff_id', $a)->where('role_id', $super)->exists());

        // 有了两位超管：放宽失效，第三位还得另一位超管复核
        $b = $this->makeStaff(53, [], 'active', true);
        $id2 = $this->postJson("/api/v1/ops/staff/$b/roles", ['role_ids' => [$super]], $h1)->assertStatus(201)->json('data.id');
        $this->getJson('/api/v1/ops/roles/changes?status=pending', $this->gw(53))->assertStatus(403);
        $this->postJson("/api/v1/ops/roles/changes/$id2/approve", [], $this->gw(53) + $this->stepUp(53))->assertStatus(403);
        $this->postJson("/api/v1/ops/roles/changes/$id2/approve", [], $this->gw(51, 'super_admin') + $this->stepUp(51, 'super_admin', 1))->assertOk(); // 换一个时间步（同一步的码防重放）
    }

    public function test_bootstrap_does_not_cover_other_changes(): void
    {
        $this->makeStaff(1, ['super_admin'], 'active', true);
        $a = $this->makeStaff(51, [], 'active', true);
        $h1 = $this->gw(1, 'super_admin') + $this->stepUp(1, 'super_admin');
        // 授普通角色：照旧要有复核权的人
        $id = $this->postJson("/api/v1/ops/staff/$a/roles", ['role_ids' => [$this->roleId('readonly')]], $h1)->assertStatus(201)->json('data.id');
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $this->gw(51) + $this->stepUp(51))->assertStatus(403)->assertJsonPath('code', 'OPS_FORBIDDEN');
        $this->getJson('/api/v1/ops/roles/changes?status=pending', $this->gw(51))->assertStatus(403);
    }
}
