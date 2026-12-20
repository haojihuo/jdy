<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StaffApiTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // FD8 F2：「添加员工」先问 users-service 是不是平台企业在职成员。30、31 是在职成员，40 在平台企业里被冻结，其余不存在
        config(['ops.users_url' => 'http://users.test', 'ops.users_token' => 'itok']);
        Http::fake(['users.test/*' => function ($req) {
            parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
            $id = (int) ($q['ids'] ?? 0);
            $known = [30 => 'active', 31 => 'active', 40 => 'frozen', 41 => null]; // 41：账号存在，但不是平台企业成员

            return Http::response(['items' => array_key_exists($id, $known) ? [['id' => $id, 'mobile' => null, 'wechat_bound' => false, 'member_status' => $known[$id]]] : []]);
        }]);
    }

    public function test_gateway_token_and_platform_company_required(): void
    {
        $this->getJson('/api/v1/ops/me', $this->gw(1, 'super_admin', [], 1, 'wrong'))->assertStatus(403)->assertJsonPath('code', 'OPS_GATEWAY_ONLY');
        $this->getJson('/api/v1/ops/me', ['Accept' => 'application/json'])->assertStatus(403);
        $this->getJson('/api/v1/ops/me', $this->gw(1, 'super_admin', [], 7))->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ONLY');
        $this->getJson('/api/v1/ops/me', $this->gw(0))->assertStatus(401);
    }

    public function test_me_for_non_staff_and_auto_enroll_super(): void
    {
        $this->getJson('/api/v1/ops/me', $this->gw(5, 'admin'))->assertOk()->assertJsonPath('data.is_staff', false)->assertJsonPath('data.perms', []);
        $this->getJson('/api/v1/ops/staff', $this->gw(5, 'admin'))->assertStatus(403)->assertJsonPath('code', 'OPS_NOT_STAFF');

        // 平台企业超管第一次来 → 自动成为超级管理员员工（F3）
        $r = $this->getJson('/api/v1/ops/me', $this->gw(1, 'super_admin', ['X-User-Name' => '老板']))->assertOk();
        $r->assertJsonPath('data.is_staff', true)->assertJsonPath('data.is_super', true)->assertJsonPath('data.staff.name', '老板');
        $this->assertCount(184, $r->json('data.perms'));
        $this->assertSame('auto', DB::table('ops_staff')->where('linked_user_id', 1)->value('enrolled_via'));
        $m = $this->getJson('/api/v1/ops/me/menu-perms', $this->gw(1, 'super_admin'))->assertOk();
        $m->assertJsonPath('data.all', true);
        $this->assertContains('platform-manage_sys-staff', $m->json('data.governed'));

        // 停用的超管不会被重新登记
        DB::table('ops_staff')->where('linked_user_id', 1)->update(['status' => 'disabled']);
        $this->getJson('/api/v1/ops/me', $this->gw(1, 'super_admin'))->assertJsonPath('data.active', false)->assertJsonPath('data.perms', []);
        $this->getJson('/api/v1/ops/staff', $this->gw(1, 'super_admin'))->assertStatus(403)->assertJsonPath('code', 'OPS_STAFF_DISABLED');
        $this->assertSame(1, DB::table('ops_staff')->count());

        // R18：开关关着时，只有「一位在职超管都没有」才自动登记（不锁死）；有在职超管就不登记
        config(['ops.auto_enroll_super' => false]);
        $this->getJson('/api/v1/ops/me', $this->gw(2, 'super_admin'))->assertJsonPath('data.is_staff', true);
        $this->getJson('/api/v1/ops/me', $this->gw(3, 'super_admin'))->assertJsonPath('data.is_staff', false);
    }

    public function test_staff_crud_and_permissions(): void
    {
        $boss = $this->makeStaff(1, ['super_admin']);
        $ro = $this->makeStaff(20, ['readonly']);
        $sre = $this->makeStaff(21, ['sre']);

        // 只读能看列表，不能改
        $list = $this->getJson('/api/v1/ops/staff', $this->gw(20))->assertOk();
        $this->assertSame(3, $list->json('data.total'));
        $this->postJson('/api/v1/ops/staff', ['linked_user_id' => 30, 'name' => '新人'], $this->gw(20))->assertStatus(403)
            ->assertJsonPath('code', 'OPS_FORBIDDEN')->assertJsonPath('data.perm', 'ops:system:staff:edit');
        // sre 连看都不能（staff:view 不在 sre 里）
        $this->getJson('/api/v1/ops/staff', $this->gw(21))->assertStatus(403);

        $h = $this->gw(1, 'super_admin');
        $new = $this->postJson('/api/v1/ops/staff', ['linked_user_id' => 30, 'name' => " 新人\x01", 'note' => '客服'], $h)->assertStatus(201);
        $id = $new->json('data.id');
        $new->assertJsonPath('data.name', '新人')->assertJsonPath('data.roles', [])->assertJsonPath('data.active', true);
        $this->postJson('/api/v1/ops/staff', ['linked_user_id' => 30, 'name' => 'x'], $h)->assertStatus(409)->assertJsonPath('code', 'STAFF_EXISTS');
        $this->postJson('/api/v1/ops/staff', ['linked_user_id' => 'x'], $h)->assertStatus(422);
        $this->postJson('/api/v1/ops/staff', ['linked_user_id' => 31, 'name' => 'y', 'expires_at' => '2001-01-01'], $h)->assertStatus(422);

        $this->putJson("/api/v1/ops/staff/$id", ['name' => '新人甲', 'expires_at' => now()->addDays(30)->toIso8601String()], $h)->assertOk()
            ->assertJsonPath('data.name', '新人甲');
        $this->getJson("/api/v1/ops/staff/$id", $this->gw(20))->assertOk()->assertJsonPath('data.perms', [])->assertJsonPath('data.sod', []);

        // 停用 / 启用 / 离职
        $this->postJson("/api/v1/ops/staff/$id/disable", ['reason' => '休假'], $h)->assertOk()->assertJsonPath('data.status', 'disabled');
        $this->postJson("/api/v1/ops/staff/$id/enable", [], $h)->assertOk()->assertJsonPath('data.status', 'active');
        DB::table('ops_staff_roles')->insert(['staff_id' => $id, 'role_id' => $this->roleId('readonly'), 'created_at' => now()]);
        DB::table('ops_data_scopes')->insert(['staff_id' => $id, 'module' => 'customer', 'scope_type' => 'companies', 'ids' => '[3]', 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/api/v1/ops/staff/$id/leave", [], $h)->assertOk()->assertJsonPath('data.status', 'left')->assertJsonPath('data.roles', []);
        $this->assertSame(0, DB::table('ops_data_scopes')->where('staff_id', $id)->count());
        $this->postJson("/api/v1/ops/staff/$id/enable", [], $h)->assertStatus(409)->assertJsonPath('code', 'STAFF_LEFT');

        // 不能对自己；最后一位超管不能停
        $this->postJson("/api/v1/ops/staff/$boss/disable", [], $h)->assertStatus(409)->assertJsonPath('code', 'SELF_FORBIDDEN');
        $boss2 = $this->makeStaff(2, ['super_admin']);
        DB::table('ops_staff')->where('id', $boss2)->update(['status' => 'disabled']);
        $this->postJson("/api/v1/ops/staff/$boss/disable", [], $this->gw(2, 'super_admin'))->assertStatus(403); // 停用的人什么都做不了
        $this->assertSame('active', DB::table('ops_staff')->where('id', $boss)->value('status'));
        $this->assertNotNull($sre);
        $this->assertNotNull($ro);
    }

    public function test_non_super_cannot_touch_super_and_last_super_guard(): void
    {
        $boss = $this->makeStaff(1, ['super_admin']);
        $mgr = $this->makeStaff(40, []);
        // 给 mgr 一个只有 staff:edit / staff:view 的自定义角色
        $rid = DB::table('ops_roles')->insertGetId(['name' => 'HR', 'builtin' => false, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ops_role_permissions')->insert([['role_id' => $rid, 'perm_key' => 'ops:system:staff:edit'], ['role_id' => $rid, 'perm_key' => 'ops:system:staff:view']]);
        DB::table('ops_staff_roles')->insert(['staff_id' => $mgr, 'role_id' => $rid, 'created_at' => now()]);
        $this->postJson("/api/v1/ops/staff/$boss/disable", [], $this->gw(40))->assertStatus(403)->assertJsonPath('code', 'SUPER_ONLY');
        $this->putJson("/api/v1/ops/staff/$boss", ['note' => 'x'], $this->gw(40))->assertStatus(403);

        $boss2 = $this->makeStaff(2, ['super_admin']);
        $this->postJson("/api/v1/ops/staff/$boss2/disable", [], $this->gw(1, 'super_admin'))->assertOk();
        // 只剩 boss 一位在职超管：boss2 想停 boss（boss2 已停用 → 403）；新超管 3 停 boss 可以，再停自己不行
        $boss3 = $this->makeStaff(3, ['super_admin']);
        $this->postJson("/api/v1/ops/staff/$boss/disable", [], $this->gw(3, 'super_admin'))->assertOk();
        $this->postJson("/api/v1/ops/staff/$boss3/leave", [], $this->gw(3, 'super_admin'))->assertStatus(409);
        $this->assertNotNull($boss3);
    }

    public function test_scopes_and_definitions(): void
    {
        $this->makeStaff(1, ['super_admin']);
        $id = $this->makeStaff(50, ['customer_service']);
        $h = $this->gw(1, 'super_admin');
        $this->getJson('/api/v1/ops/scopes', $h)->assertOk()->assertJsonCount(3, 'data.modules');
        $this->putJson("/api/v1/ops/staff/$id/scopes", ['scopes' => [
            ['module' => 'customer', 'type' => 'companies', 'ids' => [3, 3, 8]],
            ['module' => 'partner', 'type' => 'all'],
        ]], $h)->assertOk()->assertJsonPath('data.scopes.customer.ids', [3, 8])->assertJsonPath('data.scopes.partner.type', 'all');
        $this->putJson("/api/v1/ops/staff/$id/scopes", ['scopes' => [['module' => 'customer', 'type' => 'partners', 'ids' => [1]]]], $h)->assertStatus(422);
        $this->putJson("/api/v1/ops/staff/$id/scopes", ['scopes' => [['module' => 'customer', 'type' => 'companies', 'ids' => []]]], $h)->assertStatus(422);
        $this->putJson("/api/v1/ops/staff/$id/scopes", ['scopes' => [['module' => 'x', 'type' => 'all']]], $h)->assertStatus(422);
        $me = $this->getJson('/api/v1/ops/me', $this->gw(50))->assertOk();
        $me->assertJsonPath('data.scopes.customer.type', 'companies');
        // 过期的范围视为 all（不下发）
        DB::table('ops_data_scopes')->where('staff_id', $id)->where('module', 'customer')->update(['expires_at' => now()->subMinute()]);
        $this->assertNull($this->getJson('/api/v1/ops/me', $this->gw(50))->json('data.scopes.customer'));
    }

    public function test_reset_2fa_needs_step_up(): void
    {
        $this->makeStaff(1, ['super_admin'], 'active', true);
        $id = $this->makeStaff(60, ['readonly'], 'active', true);
        $h = $this->gw(1, 'super_admin');
        $this->postJson("/api/v1/ops/staff/$id/2fa-reset", [], $h)->assertStatus(428)->assertJsonPath('code', 'OPS_STEP_UP_REQUIRED')
            ->assertJsonPath('data.totp_enabled', true);
        // 别人的凭证不认
        $other = $this->stepUp(60);
        $this->postJson("/api/v1/ops/staff/$id/2fa-reset", [], $h + $other)->assertStatus(428);
        $this->postJson("/api/v1/ops/staff/$id/2fa-reset", ['reason' => '换手机'], $h + $this->stepUp(1, 'super_admin'))->assertOk();
        $this->getJson('/api/v1/ops/me', $this->gw(60))->assertJsonPath('data.totp_enabled', false);
        config(['ops.stepup_enforce' => 'off']);
        $this->postJson("/api/v1/ops/staff/$id/2fa-reset", [], $h)->assertOk();
    }

    public function test_permission_tree_and_sod(): void
    {
        $this->makeStaff(1, ['super_admin']);
        $h = $this->gw(1, 'super_admin');
        $t = $this->getJson('/api/v1/ops/permissions', $h)->assertOk();
        $this->assertSame(184, $t->json('data.total'));
        $this->assertCount(10, $t->json('data.groups'));
        $this->assertSame('g-customer', $t->json('data.groups.0.key'));
        $this->getJson('/api/v1/ops/sod', $h)->assertOk()->assertJsonCount(2, 'data.items');
        $c = $this->postJson('/api/v1/ops/sod/check', ['role_ids' => [$this->roleId('finance'), $this->roleId('sre')]], $h)->assertOk();
        $c->assertJsonPath('data.blocked', true)->assertJsonPath('data.conflicts.0.code', 'finance_vs_ops_write');
        $this->postJson('/api/v1/ops/sod/check', ['permissions' => ['ops:finance:adjust:create', 'ops:finance:adjust:approve']], $h)->assertOk()
            ->assertJsonPath('data.blocked', false)->assertJsonPath('data.conflicts.0.level', 'warn');
        $roles = $this->getJson('/api/v1/ops/roles', $h)->assertOk();
        $this->assertCount(12, $roles->json('data.items'));
        $super = collect($roles->json('data.items'))->firstWhere('code', 'super_admin');
        $this->assertSame(184, $super['perm_count']);
        $this->assertTrue($super['locked']);
    }

    public function test_add_staff_requires_active_platform_member(): void
    {
        $this->makeStaff(1, ['super_admin']);
        $h = $this->gw(1, 'super_admin');
        $this->postJson('/api/v1/ops/staff', ['linked_user_id' => 999999, 'name' => '不存在'], $h)->assertStatus(422)
            ->assertJsonPath('code', 'NOT_PLATFORM_MEMBER')->assertJsonPath('data.status', 'not_found');
        $this->postJson('/api/v1/ops/staff', ['linked_user_id' => 40, 'name' => '被冻结'], $h)->assertStatus(422)->assertJsonPath('data.status', 'inactive');
        $this->postJson('/api/v1/ops/staff', ['linked_user_id' => 41, 'name' => '外企业'], $h)->assertStatus(422)->assertJsonPath('data.status', 'not_member');
        $this->assertSame(0, DB::table('ops_staff')->where('linked_user_id', '<>', 1)->count(), '一个都没加进去');
        Http::assertSent(fn ($r) => $r->hasHeader('X-Internal-Service-Token', 'itok') && str_contains($r->url(), 'company_id=1'));

        // 没配置账号服务：拒绝（503），不放行
        config(['ops.users_token' => '']);
        $this->postJson('/api/v1/ops/staff', ['linked_user_id' => 30, 'name' => '新人'], $h)->assertStatus(503)->assertJsonPath('code', 'MEMBER_CHECK_UNAVAILABLE');
        config(['ops.users_token' => 'itok']);
        $this->postJson('/api/v1/ops/staff', ['linked_user_id' => 30, 'name' => '新人'], $h)->assertStatus(201);
    }
}
