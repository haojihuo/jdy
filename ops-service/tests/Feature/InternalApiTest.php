<?php

namespace Tests\Feature;

use App\Rbac\StaffMap;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InternalApiTest extends TestCase
{
    private function gwi(): array
    {
        return ['X-Ops-Gateway-Token' => 'test-ops-gateway', 'Accept' => 'application/json'];
    }

    private function inti(): array
    {
        return ['X-Ops-Internal-Token' => 'test-ops-internal', 'Accept' => 'application/json'];
    }

    public function test_resolve_needs_gateway_token_only(): void
    {
        $this->getJson('/api/v1/internal/ops/staff/resolve?user_id=1', $this->inti())->assertStatus(403);
        $this->getJson('/api/v1/internal/ops/staff/resolve?user_id=1', ['X-Ops-Gateway-Token' => 'x'])->assertStatus(403);
        $this->getJson('/api/v1/internal/ops/staff/check?user_id=1&perm=ops:audit:log:view', $this->gwi())->assertStatus(403);
        $this->getJson('/api/v1/internal/ops/staff/resolve', $this->gwi())->assertStatus(422);
    }

    public function test_resolve_profiles(): void
    {
        $r = $this->getJson('/api/v1/internal/ops/staff/resolve?user_id=5&company_id=1&role=admin', $this->gwi())->assertOk();
        $r->assertJsonPath('data.is_staff', false)->assertJsonPath('data.menu_keys', []);
        $this->assertContains('ops:system:role:approve', $r->json('data.stepup_perms'));

        // 超管首访自动登记
        $r = $this->getJson('/api/v1/internal/ops/staff/resolve?user_id=1&company_id=1&role=super_admin&name=%E8%80%81%E6%9D%BF', $this->gwi())->assertOk();
        $r->assertJsonPath('data.is_staff', true)->assertJsonPath('data.is_super', true)->assertJsonPath('data.menu_all', true)->assertJsonPath('data.name', '老板');
        // 别的企业的超管不会被登记
        $this->getJson('/api/v1/internal/ops/staff/resolve?user_id=9&company_id=7&role=super_admin', $this->gwi())->assertJsonPath('data.is_staff', false);

        $sid = $this->makeStaff(20, ['auditor']);
        $r = $this->getJson('/api/v1/internal/ops/staff/resolve?user_id=20&company_id=1&role=admin', $this->gwi())->assertOk();
        $r->assertJsonPath('data.staff_id', $sid)->assertJsonPath('data.is_super', false)->assertJsonPath('data.menu_all', false);
        $this->assertContains('platform-manage_enterprise-audit', $r->json('data.menu_keys'));
        $this->assertNotContains('platform-manage_sys-staff', $r->json('data.menu_keys'));
        $this->assertContains('platform-manage_sys-staff', $r->json('data.governed_menus'));

        DB::table('ops_staff')->where('id', $sid)->update(['expires_at' => now()->subDay()]);
        $this->getJson('/api/v1/internal/ops/staff/resolve?user_id=20&company_id=1', $this->gwi())->assertJsonPath('data.active', false)
            ->assertJsonPath('data.inactive_reason', 'expired')->assertJsonPath('data.perms', []);
    }

    public function test_check_and_map(): void
    {
        $sid = $this->makeStaff(30, ['customer_service']);
        $this->makeStaff(31, ['readonly'], 'disabled');
        $q = '/api/v1/internal/ops/staff/check?user_id=';
        $this->getJson($q.'30&perm=ops:customer:status:edit', $this->inti())->assertOk()->assertJsonPath('data.allowed', true)->assertJsonPath('data.staff_id', $sid);
        $this->getJson($q.'30&perm=ops:customer:gift:create', $this->inti())->assertJsonPath('data.allowed', false)->assertJsonPath('data.reason', 'missing_perm');
        $this->getJson($q.'31&perm=ops:audit:log:view', $this->inti())->assertJsonPath('data.reason', 'disabled');
        $this->getJson($q.'32&perm=ops:audit:log:view', $this->inti())->assertJsonPath('data.reason', 'not_staff');
        $this->getJson($q.'30&perm=ops:nope:x:view', $this->inti())->assertStatus(422);

        $m = $this->getJson('/api/v1/internal/ops/staff/map', $this->inti())->assertOk();
        $this->assertSame($sid, $m->json('data.users.30'));

        $path = sys_get_temp_dir().'/ops-map-'.getmypid().'.json';
        $this->assertTrue(StaffMap::write($path));
        $j = json_decode((string) file_get_contents($path), true);
        $this->assertSame(1, $j['v']);
        $this->assertSame($sid, $j['users']['30']);
        $this->assertSame('0644', substr(sprintf('%o', fileperms($path)), -4));
        @unlink($path);

        $this->artisan('ops:write-staff-map', ['--path' => $path])->assertSuccessful();
        $this->assertFileExists($path);
        @unlink($path);
    }

    public function test_seed_staff_command_idempotent(): void
    {
        $this->makeStaff(7, ['readonly'], 'left');
        $this->artisan('ops:seed-staff', ['--super' => '1,2', '--admin' => '3,7', '--names' => '1:老板,3:管理员甲'])->assertSuccessful();
        $this->assertSame('super_admin', DB::table('ops_staff')->join('ops_staff_roles', 'ops_staff.id', '=', 'staff_id')->join('ops_roles', 'ops_roles.id', '=', 'role_id')
            ->where('linked_user_id', 1)->value('code'));
        $this->assertSame('老板', DB::table('ops_staff')->where('linked_user_id', 1)->value('name'));
        $this->assertSame('platform_admin', DB::table('ops_staff')->join('ops_staff_roles', 'ops_staff.id', '=', 'staff_id')->join('ops_roles', 'ops_roles.id', '=', 'role_id')
            ->where('linked_user_id', 3)->value('code'));
        $this->assertSame('left', DB::table('ops_staff')->where('linked_user_id', 7)->value('status'), '已登记（离职）的不动');
        $n = DB::table('ops_staff')->count();
        $this->artisan('ops:seed-staff', ['--super' => '1,2', '--admin' => '3,7'])->assertSuccessful();
        $this->assertSame($n, DB::table('ops_staff')->count());
        $this->artisan('ops:sync-permissions')->assertSuccessful();
    }

    public function test_health(): void
    {
        $this->getJson('/health')->assertOk()->assertJsonPath('permissions', 184)->assertJsonPath('verify_secret_configured', true);
    }

    /** 停用、到期、离职的员工留在对照表里（还要认人），但标成不能审核；停用当场重写本机的对照表 */
    public function test_map_marks_inactive_staff(): void
    {
        $this->makeStaff(30, ['customer_service']);
        $this->makeStaff(31, [], 'disabled');
        $exp = $this->makeStaff(32);
        DB::table('ops_staff')->where('id', $exp)->update(['expires_at' => now()->subDay()]);
        $m = StaffMap::build();
        $this->assertSame([31, 32], $m['off']);
        $this->assertArrayHasKey('31', $m['users']);

        $path = sys_get_temp_dir().'/ops-map-off-'.getmypid().'.json';
        config(['ops.staff_map_path' => $path]);
        $this->makeStaff(1, ['super_admin'], 'active', true);
        $sid = (int) DB::table('ops_staff')->where('linked_user_id', 30)->value('id');
        $this->postJson("/api/v1/ops/staff/{$sid}/disable", ['reason' => 'x'], $this->gw(1, 'super_admin') + $this->stepUp(1, 'super_admin'))->assertOk();
        $this->assertContains(30, json_decode((string) file_get_contents($path), true)['off']);
        @unlink($path);
    }
}
