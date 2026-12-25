<?php

namespace Tests\Unit;

use App\Rbac\BuiltinRoles;
use App\Rbac\Catalog;
use App\Rbac\SodChecker;
use PHPUnit\Framework\TestCase;

class RbacCatalogTest extends TestCase
{
    public function test_keys_well_formed_unique_and_grouped(): void
    {
        $keys = Catalog::keys();
        $this->assertSame(count($keys), count(array_unique($keys)), '权限点重复');
        foreach (Catalog::all() as $p) {
            $this->assertMatchesRegularExpression(Catalog::KEY_PATTERN, $p['key']);
            $this->assertArrayHasKey($p['group'], Catalog::GROUPS);
            $this->assertContains($p['level'], [1, 2, 3, 4]);
            $this->assertSame(explode(':', $p['key'])[1], substr($p['group'], 2), $p['key'].' 的模块与分组不一致');
            if ($p['menu'] !== null) {
                $this->assertStringStartsWith('platform-manage_', $p['menu']);
                $this->assertStringEndsWith(':view', $p['key'], '只给 view 点登记菜单：'.$p['key']);
            }
        }
        $this->assertContains('ops:system:staff:view', $keys);
        $this->assertContains('ops:system:role:approve', Catalog::stepUpKeys());
    }

    public function test_builtin_roles_expand(): void
    {
        $all = Catalog::keys();
        $this->assertSame(count($all), count(BuiltinRoles::expand('super_admin')));
        $pa = BuiltinRoles::expand('platform_admin');
        foreach ($pa as $k) {
            $this->assertDoesNotMatchRegularExpression('/^ops:system:(staff|role|user):|^ops:customer:lifecycle:/', $k);
        }
        $this->assertContains('ops:billing:plan:edit', $pa);
        foreach (BuiltinRoles::expand('readonly') as $k) {
            $this->assertStringEndsWith(':view', $k);
        }
        $this->assertNotContains('ops:finance:adjust:approve', BuiltinRoles::expand('finance'));
        $this->assertContains('ops:finance:adjust:approve', BuiltinRoles::expand('finance_lead'));
        $this->assertSame([], BuiltinRoles::expand('nope'));
        foreach (array_keys(BuiltinRoles::all()) as $code) {
            if (! in_array($code, ['super_admin', 'platform_admin', 'readonly'], true)) {
                $this->assertNotEmpty(BuiltinRoles::expand($code), $code);
            }
        }
    }

    public function test_sod_patterns(): void
    {
        $finance = BuiltinRoles::expand('finance_lead');
        $this->assertSame(['adjust_submit_vs_approve'], array_column(SodChecker::check($finance), 'code'));
        $c = SodChecker::check(['ops:finance:refund:create', 'ops:system:change:approve']);
        $this->assertSame('finance_vs_ops_write', $c[0]['code']);
        $this->assertTrue(SodChecker::blocked($c));
        $this->assertSame([], SodChecker::check(['ops:finance:audit:view', 'ops:system:config:edit']));
    }
}
