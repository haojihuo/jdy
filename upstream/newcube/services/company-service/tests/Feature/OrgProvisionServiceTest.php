<?php

namespace Tests\Feature;

use App\Domain\Org\OrgProvisionService;
use App\Models\Company;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\OrgDept;
use App\Models\Tenant\OrgUserDept;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrgProvisionServiceTest extends TestCase
{
    private OrgProvisionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        config(['services.users.base_url' => 'http://users.test']);

        Http::fake([
            'http://users.test/api/v1/user-companies/ensure' => Http::response([
                'user_id' => 1,
                'company_id' => 1,
                'member_status' => 'active',
                'permission_level' => 'super_admin',
            ], 200),
        ]);

        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $this->createOrgTenantTables();

        $this->mock(TenantConnectionManager::class, function ($mock): void {
            $mock->shouldReceive('configureMysql')->andReturnNull();
        });

        $this->service = app(OrgProvisionService::class);
    }

    public function test_seed_creates_root_dept_creator_iam_user_and_membership(): void
    {
        $company = $this->makeCompany([
            'id' => 7,
            'name' => '天津盛世安泰科技有限公司',
            'contact' => '张经理',
            'creator_user_id' => 42,
        ]);

        $this->service->seedIfNeeded($company);

        $rootDept = OrgDept::query()->where('company_id', 7)->first();
        $this->assertNotNull($rootDept);
        $this->assertSame('天津盛世安泰科技有限公司', $rootDept->name);
        $this->assertNull($rootDept->parent_id);
        $this->assertSame('/'.$rootDept->id.'/', $rootDept->path);

        $iamUser = IamUser::query()->where('company_id', 7)->first();
        $this->assertNotNull($iamUser);
        $this->assertSame(42, $iamUser->user_id);
        $this->assertSame('张经理', $iamUser->display_name);
        $this->assertSame(IamUser::PERMISSION_SUPER_ADMIN, $iamUser->permission_level);
        $this->assertSame($rootDept->id, $iamUser->primary_dept_id);

        $membership = OrgUserDept::query()
            ->where('iam_user_id', $iamUser->id)
            ->where('dept_id', $rootDept->id)
            ->first();
        $this->assertNotNull($membership);
        $this->assertTrue($membership->is_primary);
        $this->assertTrue($membership->is_dept_head);
    }

    public function test_seed_is_idempotent(): void
    {
        $company = $this->makeCompany([
            'id' => 8,
            'name' => '幂等测试企业',
            'creator_user_id' => 9,
        ]);

        $this->service->seedIfNeeded($company);
        $this->service->seedIfNeeded($company);

        $this->assertSame(1, OrgDept::query()->where('company_id', 8)->count());
        $this->assertSame(1, IamUser::query()->where('company_id', 8)->count());
        $this->assertSame(1, OrgUserDept::query()->where('company_id', 8)->count());
    }

    public function test_seed_without_creator_only_creates_root_dept(): void
    {
        $company = $this->makeCompany([
            'id' => 9,
            'name' => '无创建人企业',
        ]);

        $this->service->seedIfNeeded($company);

        $this->assertSame(1, OrgDept::query()->where('company_id', 9)->count());
        $this->assertSame(0, IamUser::query()->where('company_id', 9)->count());
        $this->assertSame(0, OrgUserDept::query()->where('company_id', 9)->count());
    }

    public function test_seed_backfills_creator_when_root_dept_exists_without_iam_user(): void
    {
        $company = $this->makeCompany([
            'id' => 10,
            'name' => '微风集',
            'contact' => '叶子',
            'creator_user_id' => 15,
        ]);

        /** @var OrgDept $rootDept */
        $rootDept = OrgDept::query()->create([
            'company_id' => 10,
            'parent_id' => null,
            'name' => '微风集',
            'sort_order' => 0,
            'status' => 1,
            'path' => '/1/',
            'depth' => 0,
        ]);

        OrgDept::query()->create([
            'company_id' => 10,
            'parent_id' => $rootDept->id,
            'name' => '生产部',
            'sort_order' => 0,
            'status' => 1,
            'path' => '/1/2/',
            'depth' => 1,
        ]);

        $this->assertSame(0, IamUser::query()->where('company_id', 10)->count());

        $this->service->seedIfNeeded($company);

        $iamUser = IamUser::query()->where('company_id', 10)->where('user_id', 15)->first();
        $this->assertNotNull($iamUser);
        $this->assertSame('叶子', $iamUser->display_name);
        $this->assertSame(IamUser::PERMISSION_SUPER_ADMIN, $iamUser->permission_level);
        $this->assertSame($rootDept->id, $iamUser->primary_dept_id);

        $this->assertSame(2, OrgDept::query()->where('company_id', 10)->count());
        $this->assertSame(1, OrgUserDept::query()->where('company_id', 10)->count());
    }

    public function test_seed_keeps_creator_department_after_transfer(): void
    {
        $company = $this->makeCompany([
            'id' => 13,
            'name' => '调岗测试企业',
            'creator_user_id' => 21,
        ]);

        $this->service->seedIfNeeded($company);

        $rootDept = OrgDept::query()->where('company_id', 13)->firstOrFail();
        /** @var OrgDept $childDept */
        $childDept = OrgDept::query()->create([
            'company_id' => 13,
            'parent_id' => $rootDept->id,
            'name' => '01-1',
            'sort_order' => 0,
            'status' => 1,
            'path' => '/'.$rootDept->id.'/2/',
            'depth' => 1,
        ]);

        $iamUser = IamUser::query()->where('company_id', 13)->firstOrFail();
        OrgUserDept::query()->where('iam_user_id', $iamUser->id)->delete();
        OrgUserDept::query()->create([
            'company_id' => 13,
            'iam_user_id' => $iamUser->id,
            'dept_id' => $childDept->id,
            'is_primary' => true,
            'is_dept_head' => false,
        ]);
        $iamUser->forceFill(['primary_dept_id' => $childDept->id])->save();

        $this->service->seedIfNeeded($company);

        $this->assertSame($childDept->id, $iamUser->fresh()->primary_dept_id);
        $links = OrgUserDept::query()->where('iam_user_id', $iamUser->id)->get();
        $this->assertCount(1, $links);
        $this->assertSame($childDept->id, (int) $links[0]->dept_id);
        $this->assertTrue((bool) $links[0]->is_primary);
    }

    public function test_seed_repairs_creator_primary_not_in_departments(): void
    {
        $company = $this->makeCompany([
            'id' => 14,
            'name' => '主部门修复企业',
            'creator_user_id' => 22,
        ]);

        $this->service->seedIfNeeded($company);

        $rootDept = OrgDept::query()->where('company_id', 14)->firstOrFail();
        /** @var OrgDept $childDept */
        $childDept = OrgDept::query()->create([
            'company_id' => 14,
            'parent_id' => $rootDept->id,
            'name' => '子部门',
            'sort_order' => 0,
            'status' => 1,
            'path' => '/'.$rootDept->id.'/2/',
            'depth' => 1,
        ]);

        $iamUser = IamUser::query()->where('company_id', 14)->firstOrFail();
        OrgUserDept::query()->where('iam_user_id', $iamUser->id)->delete();
        OrgUserDept::query()->create([
            'company_id' => 14,
            'iam_user_id' => $iamUser->id,
            'dept_id' => $childDept->id,
            'is_primary' => false,
            'is_dept_head' => false,
        ]);

        $this->service->seedIfNeeded($company);

        $this->assertSame($childDept->id, $iamUser->fresh()->primary_dept_id);
        $links = OrgUserDept::query()->where('iam_user_id', $iamUser->id)->get();
        $this->assertCount(1, $links);
        $this->assertTrue((bool) $links[0]->is_primary);
    }

    public function test_seed_if_missing_skips_ready_org_and_backfills_missing_creator(): void
    {
        $company = $this->makeCompany([
            'id' => 15,
            'name' => '轻量检查企业',
            'creator_user_id' => 23,
        ]);

        $this->service->seedIfMissing($company);
        $iamUser = IamUser::query()->where('company_id', 15)->firstOrFail();
        $rootDept = OrgDept::query()->where('company_id', 15)->firstOrFail();

        OrgUserDept::query()->where('iam_user_id', $iamUser->id)->delete();
        $this->service->seedIfMissing($company);
        $this->assertSame(0, OrgUserDept::query()->where('iam_user_id', $iamUser->id)->count());

        $iamUser->forceDelete();
        $this->service->seedIfMissing($company);
        $restored = IamUser::query()->where('company_id', 15)->where('user_id', 23)->firstOrFail();
        $this->assertSame($rootDept->id, $restored->primary_dept_id);
        $this->assertSame(1, OrgUserDept::query()->where('iam_user_id', $restored->id)->count());
    }

    public function test_repair_moves_creator_primary_off_auto_linked_root(): void
    {
        $company = $this->makeCompany([
            'id' => 16,
            'name' => '历史数据企业',
            'creator_user_id' => 24,
        ]);
        $this->service->seedIfNeeded($company);

        $rootDept = OrgDept::query()->where('company_id', 16)->firstOrFail();
        /** @var OrgDept $childDept */
        $childDept = OrgDept::query()->create([
            'company_id' => 16,
            'parent_id' => $rootDept->id,
            'name' => '01-1',
            'sort_order' => 0,
            'status' => 1,
            'path' => '/'.$rootDept->id.'/2/',
            'depth' => 1,
        ]);
        $iamUser = IamUser::query()->where('company_id', 16)->firstOrFail();
        OrgUserDept::query()->create([
            'company_id' => 16,
            'iam_user_id' => $iamUser->id,
            'dept_id' => $childDept->id,
            'is_primary' => true,
            'is_dept_head' => true,
        ]);

        $this->assertNotNull($this->service->repairCreatorPrimaryDepartment($company, false));
        $this->assertSame($rootDept->id, $iamUser->fresh()->primary_dept_id);
        $this->assertSame(2, OrgUserDept::query()->where('iam_user_id', $iamUser->id)->count());

        $this->assertNotNull($this->service->repairCreatorPrimaryDepartment($company, true));
        $this->assertSame($childDept->id, $iamUser->fresh()->primary_dept_id);
        $links = OrgUserDept::query()->where('iam_user_id', $iamUser->id)->get();
        $this->assertCount(1, $links);
        $this->assertSame($childDept->id, (int) $links[0]->dept_id);

        $this->assertNull($this->service->repairCreatorPrimaryDepartment($company, true));
    }

    public function test_repair_skips_creator_without_conflicting_primary(): void
    {
        $company = $this->makeCompany([
            'id' => 17,
            'name' => '正常企业',
            'creator_user_id' => 25,
        ]);
        $this->service->seedIfNeeded($company);

        $this->assertNull($this->service->repairCreatorPrimaryDepartment($company, true));
        $this->assertSame(1, OrgUserDept::query()->where('company_id', 17)->count());
    }

    public function test_rename_root_when_name_still_equals_old_company_name(): void
    {
        $company = $this->makeCompany([
            'id' => 11,
            'name' => '新公司名B',
        ]);

        OrgDept::query()->create([
            'company_id' => 11,
            'parent_id' => null,
            'name' => '旧公司名A',
            'sort_order' => 0,
            'status' => 1,
            'path' => '/1/',
            'depth' => 0,
        ]);

        $changed = $this->service->renameRootIfMatchesOldCompanyName($company, '旧公司名A', '新公司名B');

        $this->assertTrue($changed);
        $this->assertSame('新公司名B', OrgDept::query()->where('company_id', 11)->whereNull('parent_id')->value('name'));
    }

    public function test_rename_root_skips_when_root_was_manually_renamed(): void
    {
        $company = $this->makeCompany([
            'id' => 12,
            'name' => '新公司名B',
        ]);

        OrgDept::query()->create([
            'company_id' => 12,
            'parent_id' => null,
            'name' => '手动改过的根部门',
            'sort_order' => 0,
            'status' => 1,
            'path' => '/1/',
            'depth' => 0,
        ]);

        $changed = $this->service->renameRootIfMatchesOldCompanyName($company, '旧公司名A', '新公司名B');

        $this->assertFalse($changed);
        $this->assertSame(
            '手动改过的根部门',
            OrgDept::query()->where('company_id', 12)->whereNull('parent_id')->value('name')
        );
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeCompany(array $attributes): Company
    {
        $company = (new Company)->forceFill($attributes);
        $company->exists = true;

        return $company;
    }

    private function createOrgTenantTables(): void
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

        Schema::connection($conn)->create('iam_user', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->string('employee_no', 32)->nullable();
            $table->string('display_name', 64);
            $table->string('email', 128)->nullable();
            $table->string('permission_level', 16)->default('employee');
            $table->unsignedBigInteger('primary_dept_id')->nullable();
            $table->unsignedTinyInteger('employment_status')->default(1);
            $table->string('remark', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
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
