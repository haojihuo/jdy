<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RoleChangeTest extends TestCase
{
    private int $boss;

    private int $boss2;

    private array $h1;

    private array $h2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->boss = $this->makeStaff(1, ['super_admin'], 'active', true);
        $this->boss2 = $this->makeStaff(2, ['super_admin'], 'active', true);
        $this->h1 = $this->gw(1, 'super_admin') + $this->stepUp(1, 'super_admin');
        $this->h2 = $this->gw(2, 'super_admin') + $this->stepUp(2, 'super_admin');
    }

    public function test_create_role_needs_second_person(): void
    {
        $this->postJson('/api/v1/ops/roles', ['name' => '客服组长', 'permissions' => ['ops:customer:center:view']], $this->gw(1, 'super_admin'))
            ->assertStatus(428);
        $c = $this->postJson('/api/v1/ops/roles', ['name' => '客服组长', 'description' => '带班', 'permissions' => ['ops:customer:center:view', 'ops:customer:followup:edit'], 'note' => '新组'], $this->h1)
            ->assertStatus(201);
        $id = $c->json('data.id');
        $c->assertJsonPath('data.status', 'pending')->assertJsonPath('data.requested_by_me', true)->assertJsonPath('data.actions.approve', false)
            ->assertJsonPath('data.actions.withdraw', true)->assertJsonPath('data.diff.2.after', ['ops:customer:center:view', 'ops:customer:followup:edit']);
        $this->assertFalse(DB::table('ops_roles')->where('name', '客服组长')->exists(), '复核前不生效');
        // 同名再提 → 已有 pending
        $this->postJson('/api/v1/ops/roles', ['name' => '客服组长', 'permissions' => []], $this->h1)->assertStatus(409)->assertJsonPath('code', 'CHANGE_PENDING');
        $this->postJson('/api/v1/ops/roles', ['name' => 'X', 'permissions' => ['ops:nope:x:view']], $this->h1)->assertStatus(422)->assertJsonPath('code', 'UNKNOWN_PERMISSION');

        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $this->h1)->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->postJson("/api/v1/ops/roles/changes/$id/reject", ['reason' => 'x'], $this->h1)->assertStatus(403);
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $this->gw(2, 'super_admin'))->assertStatus(428);
        $list = $this->getJson('/api/v1/ops/roles/changes?status=pending', $this->gw(2, 'super_admin'))->assertOk();
        $list->assertJsonPath('data.pending_count', 1)->assertJsonPath('data.items.0.actions.approve', true);
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", ['note' => 'ok'], $this->h2)->assertOk()->assertJsonPath('data.status', 'approved');
        $rid = (int) DB::table('ops_roles')->where('name', '客服组长')->value('id');
        $this->assertSame(['ops:customer:center:view', 'ops:customer:followup:edit'], DB::table('ops_role_permissions')->where('role_id', $rid)->orderBy('perm_key')->pluck('perm_key')->all());
        $this->postJson("/api/v1/ops/roles/changes/$id/approve", [], $this->h2)->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');
        $this->getJson('/api/v1/ops/roles/changes?status=history', $this->gw(1, 'super_admin'))->assertOk()->assertJsonPath('data.items.0.reviewed_by_staff_id', $this->boss2);
    }

    public function test_update_delete_locked_builtin_and_stale(): void
    {
        $super = $this->roleId('super_admin');
        $this->putJson("/api/v1/ops/roles/$super", ['permissions' => []], $this->h1)->assertStatus(409)->assertJsonPath('code', 'ROLE_LOCKED');
        $this->deleteJson('/api/v1/ops/roles/'.$this->roleId('sre'), [], $this->h1)->assertStatus(409)->assertJsonPath('code', 'ROLE_BUILTIN');
        $ro = $this->roleId('readonly');
        $this->putJson("/api/v1/ops/roles/$ro", ['name' => '只读审计'], $this->h1)->assertStatus(422)->assertJsonPath('code', 'NO_CHANGE');

        $c1 = $this->putJson("/api/v1/ops/roles/$ro", ['permissions' => ['ops:audit:log:view']], $this->h1)->assertStatus(201);
        $c1->assertJsonPath('data.diff.0.key', 'permissions');
        // 别人先改了这个角色（版本变了）→ 复核时 STALE_VERSION，单子保持 pending
        DB::table('ops_roles')->where('id', $ro)->increment('version');
        $this->postJson('/api/v1/ops/roles/changes/'.$c1->json('data.id').'/approve', [], $this->h2)->assertStatus(409)->assertJsonPath('code', 'STALE_VERSION');
        $this->postJson('/api/v1/ops/roles/changes/'.$c1->json('data.id').'/reject', ['reason' => ''], $this->h2)->assertStatus(422)->assertJsonPath('code', 'REASON_REQUIRED');
        $this->postJson('/api/v1/ops/roles/changes/'.$c1->json('data.id').'/withdraw', [], $this->gw(2, 'super_admin'))->assertStatus(403)->assertJsonPath('code', 'NOT_REQUESTER');
        $this->postJson('/api/v1/ops/roles/changes/'.$c1->json('data.id').'/withdraw', ['reason' => '重提'], $this->gw(1, 'super_admin'))->assertOk()->assertJsonPath('data.status', 'withdrawn');

        // 自定义角色：改名 + 删除（删除时收回已授出的）
        $rid = DB::table('ops_roles')->insertGetId(['name' => '临时', 'builtin' => false, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        $s = $this->makeStaff(70, []);
        DB::table('ops_staff_roles')->insert(['staff_id' => $s, 'role_id' => $rid, 'created_at' => now()]);
        $u = $this->putJson("/api/v1/ops/roles/$rid", ['name' => '临时 2', 'permissions' => ['ops:audit:log:view']], $this->h1)->assertStatus(201);
        $this->postJson('/api/v1/ops/roles/changes/'.$u->json('data.id').'/approve', [], $this->h2)->assertOk();
        $this->assertSame('临时 2', DB::table('ops_roles')->where('id', $rid)->value('name'));
        $this->getJson('/api/v1/ops/me', $this->gw(70))->assertJsonPath('data.perms', ['ops:audit:log:view']);
        $d = $this->deleteJson("/api/v1/ops/roles/$rid", ['note' => '不用了'], $this->h1)->assertStatus(201);
        $d->assertJsonPath('data.summary', '已授出 1 人，通过后一并收回');
        $this->postJson('/api/v1/ops/roles/changes/'.$d->json('data.id').'/approve', [], $this->h2)->assertOk();
        $this->assertFalse(DB::table('ops_roles')->where('id', $rid)->exists());
        $this->getJson('/api/v1/ops/me', $this->gw(70))->assertJsonPath('data.perms', []);
    }

    public function test_staff_roles_grant_rules(): void
    {
        $s = $this->makeStaff(80, []);
        $fin = $this->roleId('finance');
        $sre = $this->roleId('sre');
        $ro = $this->roleId('readonly');

        $c = $this->postJson("/api/v1/ops/staff/$s/roles", ['role_ids' => [$ro]], $this->h1)->assertStatus(201);
        $c->assertJsonPath('data.kind', 'staff.roles')->assertJsonPath('data.diff.0.after', ['只读审计']);
        $this->postJson("/api/v1/ops/staff/$s/roles", ['role_ids' => [$fin]], $this->h1)->assertStatus(409)->assertJsonPath('code', 'CHANGE_PENDING');
        $this->postJson('/api/v1/ops/roles/changes/'.$c->json('data.id').'/approve', [], $this->h2)->assertOk();
        $this->getJson("/api/v1/ops/staff/$s", $this->gw(1, 'super_admin'))->assertJsonPath('data.roles.0.code', 'readonly');

        // SoD block：财务 + 运维 → 非超管不行；超管不带原因不行；带原因可以，复核通过
        $this->postJson("/api/v1/ops/staff/$s/roles", ['role_ids' => [$fin, $sre]], $this->h1)->assertStatus(422)->assertJsonPath('code', 'SOD_BLOCKED');
        $c2 = $this->postJson("/api/v1/ops/staff/$s/roles", ['role_ids' => [$fin, $sre], 'sod_override_reason' => '小团队临时兼任'], $this->h1)->assertStatus(201);
        $this->assertStringContainsString('超管强制', $c2->json('data.summary'));
        $this->postJson('/api/v1/ops/roles/changes/'.$c2->json('data.id').'/approve', [], $this->h2)->assertOk();
        $this->assertCount(2, DB::table('ops_staff_roles')->where('staff_id', $s)->get());

        // 不能复核给自己授角色的单
        $c3 = $this->postJson('/api/v1/ops/staff/'.$this->boss2.'/roles', ['role_ids' => [$this->roleId('super_admin'), $ro]], $this->h1)->assertStatus(201);
        $this->postJson('/api/v1/ops/roles/changes/'.$c3->json('data.id').'/approve', [], $this->h2)->assertStatus(403)->assertJsonPath('code', 'SELF_GRANT_FORBIDDEN');
        $this->postJson('/api/v1/ops/roles/changes/'.$c3->json('data.id').'/withdraw', [], $this->gw(1, 'super_admin'))->assertOk();

        // 收回最后一位在职超管的超管角色 → LAST_SUPER
        DB::table('ops_staff')->where('id', $this->boss2)->update(['status' => 'disabled']);
        $this->postJson('/api/v1/ops/staff/'.$this->boss.'/roles', ['role_ids' => [$ro]], $this->h1)->assertStatus(409)->assertJsonPath('code', 'LAST_SUPER');
    }

    public function test_super_role_grant_needs_super_on_both_sides(): void
    {
        // 一个拥有 role:edit + role:approve 的非超管
        $rid = DB::table('ops_roles')->insertGetId(['name' => '权限管理员', 'builtin' => false, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        foreach (['ops:system:role:edit', 'ops:system:role:approve', 'ops:system:role:view', 'ops:system:staff:view'] as $p) {
            DB::table('ops_role_permissions')->insert(['role_id' => $rid, 'perm_key' => $p]);
        }
        $adm = $this->makeStaff(90, [], 'active', true);
        DB::table('ops_staff_roles')->insert(['staff_id' => $adm, 'role_id' => $rid, 'created_at' => now()]);
        $target = $this->makeStaff(91, []);
        $ha = $this->gw(90) + $this->stepUp(90);
        $this->postJson("/api/v1/ops/staff/$target/roles", ['role_ids' => [$this->roleId('super_admin')]], $ha)->assertStatus(403)->assertJsonPath('code', 'SUPER_ONLY');
        $c = $this->postJson("/api/v1/ops/staff/$target/roles", ['role_ids' => [$this->roleId('super_admin')]], $this->h1)->assertStatus(201);
        $this->postJson('/api/v1/ops/roles/changes/'.$c->json('data.id').'/approve', [], $ha)->assertStatus(403)->assertJsonPath('code', 'SUPER_ONLY');
        // 非超管之间：A 提 B 审 可以
        $c2 = $this->postJson("/api/v1/ops/staff/$target/roles", ['role_ids' => [$this->roleId('readonly')]], $ha);
        $c2->assertStatus(409); // 还有一张 pending（超管那张）
        $this->postJson('/api/v1/ops/roles/changes/'.$c->json('data.id').'/approve', [], $this->h2)->assertOk();
        $this->getJson('/api/v1/ops/me', $this->gw(91))->assertJsonPath('data.is_super', true);
    }

    public function test_left_staff_pending_change_withdrawn(): void
    {
        $s = $this->makeStaff(95, []);
        $c = $this->postJson("/api/v1/ops/staff/$s/roles", ['role_ids' => [$this->roleId('readonly')]], $this->h1)->assertStatus(201);
        $this->postJson("/api/v1/ops/staff/$s/leave", [], $this->gw(2, 'super_admin'))->assertOk();
        $this->assertSame('withdrawn', DB::table('ops_role_changes')->where('id', $c->json('data.id'))->value('status'));
        $this->postJson("/api/v1/ops/staff/$s/roles", ['role_ids' => [$this->roleId('readonly')]], $this->h1)->assertStatus(409)->assertJsonPath('code', 'STAFF_LEFT');
    }
}
