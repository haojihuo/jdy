<?php

namespace Tests\Feature;

use App\Gateway\PermissionResolver;
use App\Models\HsRoleMapping;
use App\Models\HsSystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PermissionResolverTest extends TestCase
{
    use RefreshDatabase;

    private function system(): HsSystem
    {
        return HsSystem::query()->create([
            'company_id' => 7, 'slug' => 'safety', 'name' => '安全', 'status' => 'draft',
            'manifest' => ['name' => '安全', 'slug' => 'safety', 'permissions' => [
                ['key' => 'hazard.view', 'label' => '查看', 'default' => ['levels' => ['super_admin', 'admin', 'employee'], 'data_scope' => ['employee' => 'dept', 'admin' => 'all']]],
                ['key' => 'hazard.report', 'label' => '上报'],
                ['key' => 'hazard.review', 'label' => '复查', 'default' => ['levels' => ['super_admin', 'admin']]],
            ]],
        ]);
    }

    public function test_seed_defaults_from_manifest_and_resolve(): void
    {
        $s = $this->system();
        $r = new PermissionResolver;
        $this->assertSame(8, $r->seedDefaults($s));
        $this->assertSame(0, $r->seedDefaults($s), '已有映射不重复初始化');

        $emp = $r->resolve($s, 100, 'employee', [3]);
        $this->assertSame(['hazard.report' => 'self', 'hazard.view' => 'dept'], $emp);

        $admin = $r->resolve($s, 101, 'admin', []);
        $this->assertSame(['hazard.report' => 'all', 'hazard.review' => 'all', 'hazard.view' => 'all'], $admin);

        $super = $r->resolve($s, 1, 'super_admin', []);
        $this->assertSame(['hazard.view' => 'all', 'hazard.report' => 'all', 'hazard.review' => 'all'], $super, '超管全权限 all');
    }

    public function test_dept_and_user_subjects_widen_scope(): void
    {
        $s = $this->system();
        HsRoleMapping::query()->create(['system_id' => $s->id, 'permission' => 'hazard.view', 'subject_type' => 'level', 'subject_id' => 'employee', 'data_scope' => 'self']);
        HsRoleMapping::query()->create(['system_id' => $s->id, 'permission' => 'hazard.view', 'subject_type' => 'dept', 'subject_id' => '9', 'data_scope' => 'all']);
        HsRoleMapping::query()->create(['system_id' => $s->id, 'permission' => 'hazard.review', 'subject_type' => 'user', 'subject_id' => '100', 'data_scope' => 'dept']);
        $r = new PermissionResolver;
        $this->assertSame(['hazard.view' => 'self'], $r->resolve($s, 5, 'employee', [1]));
        $this->assertSame(['hazard.view' => 'all'], $r->resolve($s, 5, 'employee', [9]), '部门映射把范围放宽到 all');
        $this->assertSame(['hazard.review' => 'dept', 'hazard.view' => 'self'], $r->resolve($s, 100, 'employee', [1]));
    }

    public function test_visibility_rule(): void
    {
        $s = $this->system();
        $s->visibility = ['all' => false, 'levels' => ['admin'], 'dept_ids' => [3], 'user_ids' => [77]];
        $this->assertTrue($s->visibleTo(1, 'super_admin', []));
        $this->assertTrue($s->visibleTo(2, 'admin', []));
        $this->assertTrue($s->visibleTo(3, 'employee', [3, 4]));
        $this->assertTrue($s->visibleTo(77, 'employee', []));
        $this->assertFalse($s->visibleTo(8, 'employee', [4]));
        $s->visibility = ['all' => true];
        $this->assertTrue($s->visibleTo(8, 'employee', []));
    }
}
