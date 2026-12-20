<?php

namespace Tests\Feature;

use App\Rbac\BuiltinRoles;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * R18 / RT1 补测：「平台管理员（过渡）」不碰钱。已有库里的 platform_admin 由迁移 2026_12_28_000002 一次性收回动钱的点：
 * 只删这些点、角色版本 +1、别的角色和别的点不动、再跑一次什么都不改；持有人 /me 里随即看不到这些点。
 */
class R18PlatformAdminMoneyTest extends TestCase
{
    public function test_existing_platform_admin_loses_money_perms(): void
    {
        $pa = (int) DB::table('ops_roles')->where('code', BuiltinRoles::PLATFORM_ADMIN)->value('id');
        $lead = (int) DB::table('ops_roles')->where('code', 'finance_lead')->value('id');
        $this->assertGreaterThan(0, $pa);
        // 造一个「旧库」：上线前展开的过渡角色带着全部财务点
        $old = ['ops:finance:adjust:create', 'ops:finance:adjust:approve', 'ops:finance:refund:approve', 'ops:finance:transfer:approve', 'ops:finance:settlement:approve',
            'ops:promo:commission:approve', 'ops:billing:grant:create', 'ops:market:dual:approve'];
        foreach ($old as $k) {
            DB::table('ops_role_permissions')->insertOrIgnore(['role_id' => $pa, 'perm_key' => $k]);
        }
        $keep = DB::table('ops_role_permissions')->where('role_id', $pa)->whereNotIn('perm_key', $old)->count();
        $leadBefore = DB::table('ops_role_permissions')->where('role_id', $lead)->count();
        $v = (int) DB::table('ops_roles')->where('id', $pa)->value('version');
        $this->makeStaff(30, [BuiltinRoles::PLATFORM_ADMIN]);
        $this->assertContains('ops:finance:refund:approve', $this->getJson('/api/v1/ops/me', $this->gw(30, 'admin'))->assertOk()->json('data.perms'));

        $gone = BuiltinRoles::revokeMoneyFromPlatformAdmin();
        sort($gone);
        $want = $old;
        sort($want);
        $this->assertSame($want, $gone);
        $this->assertSame(0, DB::table('ops_role_permissions')->where('role_id', $pa)->whereIn('perm_key', $old)->count());
        $this->assertSame($keep, DB::table('ops_role_permissions')->where('role_id', $pa)->count(), '不动钱的点一个不少');
        $this->assertSame($v + 1, (int) DB::table('ops_roles')->where('id', $pa)->value('version'));
        $this->assertSame($leadBefore, DB::table('ops_role_permissions')->where('role_id', $lead)->count(), '财务主管不受影响');
        $this->assertSame([], BuiltinRoles::revokeMoneyFromPlatformAdmin(), '幂等');
        $this->assertSame($v + 1, (int) DB::table('ops_roles')->where('id', $pa)->value('version'));

        $perms = $this->getJson('/api/v1/ops/me', $this->gw(30, 'admin'))->assertOk()->json('data.perms');
        foreach ($old as $k) {
            $this->assertNotContains($k, $perms, $k);
        }
        $this->assertContains('ops:finance:audit:view', $perms);
    }
}
