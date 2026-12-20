<?php

namespace Tests\Feature;

use App\Domain\Org\OrgDeptConflictException;
use App\Domain\Org\OrgDeptNotFoundException;
use App\Domain\Org\OrgDeptService;
use App\Models\Tenant\OrgDept;
use App\Models\Tenant\OrgUserDept;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrgDeptServiceTest extends TestCase
{
    private OrgDeptService $service;

    private int $companyId = 100;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);

        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $this->createOrgTables();

        OrgDept::query()->create([
            'company_id' => $this->companyId,
            'parent_id' => null,
            'name' => '天津盛世安泰科技有限公司',
            'sort_order' => 0,
            'status' => 1,
            'path' => '/1/',
            'depth' => 0,
        ]);

        $this->service = app(OrgDeptService::class);
    }

    public function test_tree_returns_nested_structure(): void
    {
        $production = $this->service->create($this->companyId, 1, '生产部', 1);
        $this->service->create($this->companyId, $production->id, 'A车间', 1);
        $this->service->create($this->companyId, $production->id, 'B车间', 2);

        $tree = $this->service->tree($this->companyId);

        $this->assertCount(1, $tree);
        $this->assertSame('天津盛世安泰科技有限公司', $tree[0]['name']);
        $this->assertCount(1, $tree[0]['children']);
        $this->assertSame('生产部', $tree[0]['children'][0]['name']);
        $this->assertCount(2, $tree[0]['children'][0]['children']);
    }

    public function test_create_rejects_duplicate_sibling_name(): void
    {
        $this->service->create($this->companyId, 1, '人事部', 1);

        $this->expectException(OrgDeptConflictException::class);
        $this->service->create($this->companyId, 1, '人事部', 2);
    }

    public function test_delete_rejects_department_with_children(): void
    {
        $production = $this->service->create($this->companyId, 1, '生产部', 1);
        $this->service->create($this->companyId, $production->id, 'A车间', 1);

        $this->expectException(OrgDeptConflictException::class);
        $this->service->delete($this->companyId, $production->id);
    }

    public function test_delete_rejects_department_with_members(): void
    {
        $hr = $this->service->create($this->companyId, 1, '人事部', 1);

        OrgUserDept::query()->create([
            'company_id' => $this->companyId,
            'iam_user_id' => 9,
            'dept_id' => $hr->id,
            'is_primary' => true,
            'is_dept_head' => false,
            'joined_at' => now(),
        ]);

        $this->expectException(OrgDeptConflictException::class);
        $this->service->delete($this->companyId, $hr->id);
    }

    public function test_move_updates_descendant_paths(): void
    {
        $production = $this->service->create($this->companyId, 1, '生产部', 1);
        $workshopA = $this->service->create($this->companyId, $production->id, 'A车间', 1);
        $hr = $this->service->create($this->companyId, 1, '人事部', 2);

        $this->service->move($this->companyId, $workshopA->id, ['parent_id' => $hr->id]);

        $moved = OrgDept::query()->find($workshopA->id);
        $this->assertNotNull($moved);
        $this->assertSame($hr->id, $moved->parent_id);
        $this->assertStringContainsString('/'.$hr->id.'/', $moved->path);
    }

    public function test_tree_include_member_count(): void
    {
        $hr = $this->service->create($this->companyId, 1, '人事部', 1);

        OrgUserDept::query()->create([
            'company_id' => $this->companyId,
            'iam_user_id' => 1,
            'dept_id' => $hr->id,
            'is_primary' => true,
            'is_dept_head' => false,
            'joined_at' => now(),
        ]);
        OrgUserDept::query()->create([
            'company_id' => $this->companyId,
            'iam_user_id' => 2,
            'dept_id' => $hr->id,
            'is_primary' => false,
            'is_dept_head' => false,
            'joined_at' => now(),
        ]);

        $tree = $this->service->tree($this->companyId, true);
        $hrNode = collect($tree[0]['children'])->firstWhere('name', '人事部');
        $this->assertNotNull($hrNode);
        $this->assertSame(2, $hrNode['member_count']);
    }

    public function test_tree_subtree_member_count_includes_child_departments(): void
    {
        $production = $this->service->create($this->companyId, 1, '生产部', 1);
        $workshopA = $this->service->create($this->companyId, $production->id, 'A车间', 1);
        $workshopB = $this->service->create($this->companyId, $production->id, 'B车间', 2);

        OrgUserDept::query()->create([
            'company_id' => $this->companyId,
            'iam_user_id' => 10,
            'dept_id' => $workshopA->id,
            'is_primary' => true,
            'is_dept_head' => false,
            'joined_at' => now(),
        ]);
        OrgUserDept::query()->create([
            'company_id' => $this->companyId,
            'iam_user_id' => 11,
            'dept_id' => $workshopB->id,
            'is_primary' => true,
            'is_dept_head' => false,
            'joined_at' => now(),
        ]);
        OrgUserDept::query()->create([
            'company_id' => $this->companyId,
            'iam_user_id' => 12,
            'dept_id' => $production->id,
            'is_primary' => true,
            'is_dept_head' => false,
            'joined_at' => now(),
        ]);

        $tree = $this->service->tree($this->companyId, true);
        $productionNode = collect($tree[0]['children'])->firstWhere('name', '生产部');
        $this->assertNotNull($productionNode);
        $this->assertSame(3, $productionNode['member_count']);

        $workshopANode = collect($productionNode['children'])->firstWhere('name', 'A车间');
        $this->assertNotNull($workshopANode);
        $this->assertSame(1, $workshopANode['member_count']);
    }

    public function test_resolve_import_department_by_parent_and_leaf_path(): void
    {
        $production = $this->service->create($this->companyId, 1, '生产部', 1);
        $workshopA = $this->service->create($this->companyId, $production->id, 'A车间', 1);
        $this->service->create($this->companyId, $production->id, 'B车间', 2);

        $deptId = $this->service->resolveImportDepartmentId($this->companyId, '生产部/A车间');

        $this->assertSame($workshopA->id, $deptId);
    }

    public function test_resolve_import_department_by_unique_name(): void
    {
        $hr = $this->service->create($this->companyId, 1, '人事部', 1);

        $deptId = $this->service->resolveImportDepartmentId($this->companyId, '人事部');

        $this->assertSame($hr->id, $deptId);
    }

    public function test_resolve_import_department_by_full_root_path(): void
    {
        $production = $this->service->create($this->companyId, 1, '生产部', 1);
        $workshopA = $this->service->create($this->companyId, $production->id, 'A车间', 1);

        $deptId = $this->service->resolveImportDepartmentId(
            $this->companyId,
            '天津盛世安泰科技有限公司/生产部/A车间'
        );

        $this->assertSame($workshopA->id, $deptId);
    }

    public function test_resolve_import_department_rejects_ambiguous_leaf_name(): void
    {
        $production = $this->service->create($this->companyId, 1, '生产部', 1);
        $hr = $this->service->create($this->companyId, 1, '人事部', 2);
        $this->service->create($this->companyId, $production->id, 'A车间', 1);
        $this->service->create($this->companyId, $hr->id, 'A车间', 1);

        $this->expectException(OrgDeptConflictException::class);
        $this->service->resolveImportDepartmentId($this->companyId, 'A车间');
    }

    public function test_resolve_import_department_rejects_missing_parent_leaf_path(): void
    {
        $this->service->create($this->companyId, 1, '生产部', 1);

        $this->expectException(OrgDeptNotFoundException::class);
        $this->service->resolveImportDepartmentId($this->companyId, '生产部/A车间');
    }

    private function createOrgTables(): void
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        Schema::connection($conn)->create('org_dept', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name', 128);
            $table->integer('sort_order')->default(0);
            $table->unsignedTinyInteger('status')->default(1);
            $table->string('path', 512);
            $table->unsignedTinyInteger('depth')->default(0);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection($conn)->create('org_user_dept', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('iam_user_id');
            $table->unsignedBigInteger('dept_id');
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_dept_head')->default(false);
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();
        });
    }
}
