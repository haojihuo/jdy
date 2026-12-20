<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Tenant\AdminPermGroup;
use App\Models\Tenant\AdminPermGroupItem;
use App\Models\Tenant\AdminPermGroupMember;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\OrgDept;
use App\Models\Tenant\OrgUserDept;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrgDirectoryProjectionTest extends TestCase
{
    use RefreshDatabase;

    private const DENIED = "\u{6CA1}\u{6709}\u{7EC4}\u{7EC7}\u{6210}\u{5458}\u{7BA1}\u{7406}\u{6743}\u{9650}";

    /** @var list<string> */
    private const SELECTOR_KEYS = [
        'id',
        'user_id',
        'display_name',
        'avatar_file_id',
        'employee_no',
        'member_status',
        'primary_dept_id',
        'primary_department_name',
        'departments',
    ];

    /** @var list<string> */
    private const FORBIDDEN_KEYS = [
        'mobile',
        'email',
        'permission_level',
        'wechat_bound',
        'weixin_oa_bound',
        'weixin_oa_openid',
        'has_transfer_history',
        'is_creator',
    ];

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
        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $this->createTenantTables();

        $this->mock(TenantConnectionManager::class, function ($mock): void {
            $mock->shouldReceive('configureMysql')->andReturnNull();
        });
        $this->mock(TenantMysqlMigrationService::class, function ($mock): void {
            $mock->shouldReceive('ensureSchema')->andReturnNull();
        });

        Http::fake([
            'http://users.test/api/v1/users/batch*' => Http::response([
                'items' => [
                    ['id' => 21, 'mobile' => '13800000021', 'wechat_bound' => false, 'member_status' => 'active'],
                    ['id' => 22, 'mobile' => '13800000022', 'wechat_bound' => true, 'member_status' => 'frozen'],
                    ['id' => 23, 'mobile' => '13800000023', 'wechat_bound' => false, 'member_status' => 'active'],
                    ['id' => 31, 'mobile' => '13800000031', 'wechat_bound' => false, 'member_status' => 'active'],
                    ['id' => 41, 'mobile' => '13800000041', 'wechat_bound' => false, 'member_status' => 'active'],
                ],
            ], 200),
            'http://users.test/api/v1/users/search-mobile*' => Http::response([
                'user_ids' => [22],
            ], 200),
        ]);
    }

    public function test_employee_directory_keeps_selector_fields_only(): void
    {
        $company = $this->company();
        $dept = $this->dept($company->id, 'Root');
        $employee = $this->iam($company->id, 21, IamUser::PERMISSION_EMPLOYEE, 'Employee A', 'E001', 'secret@example.com', $dept->id);
        $other = $this->iam($company->id, 22, IamUser::PERMISSION_EMPLOYEE, 'Employee B', 'E002', 'other@example.com', $dept->id);
        $super = $this->iam($company->id, 23, IamUser::PERMISSION_SUPER_ADMIN, 'Super', 'E003', 'super@example.com', $dept->id);
        $this->link($company->id, (int) $employee->id, (int) $dept->id, true);
        $this->link($company->id, (int) $other->id, (int) $dept->id, false);
        $this->link($company->id, (int) $super->id, (int) $dept->id, false);

        $list = $this->withHeaders($this->headers($company->id, 21))
            ->getJson('/api/v1/org/members?page=1&page_size=10');

        $list->assertOk();
        $this->assertEqualsCanonicalizing(['items', 'total', 'page', 'page_size'], array_keys($list->json()));
        $this->assertSame(3, $list->json('total'));
        $payload = json_encode($list->json('items'), JSON_UNESCAPED_UNICODE);
        $this->assertIsString($payload);
        $this->assertStringNotContainsString('13800000022', $payload);
        $this->assertStringNotContainsString('secret@example.com', $payload);
        foreach ($list->json('items') as $item) {
            $this->assertEqualsCanonicalizing(self::SELECTOR_KEYS, array_keys($item));
            foreach (self::FORBIDDEN_KEYS as $key) {
                $this->assertArrayNotHasKey($key, $item);
            }
            $this->assertEqualsCanonicalizing(
                ['dept_id', 'dept_name', 'is_primary'],
                array_keys($item['departments'][0])
            );
        }
        $frozen = collect($list->json('items'))->firstWhere('user_id', 22);
        $this->assertSame('frozen', $frozen['member_status']);

        $detail = $this->withHeaders($this->headers($company->id, 21))
            ->getJson('/api/v1/org/members/'.$other->id);
        $detail->assertOk();
        $this->assertEqualsCanonicalizing(self::SELECTOR_KEYS, array_keys($detail->json()));
        $this->assertArrayNotHasKey('mobile', $detail->json());

        $filtered = $this->withHeaders($this->headers($company->id, 21))
            ->getJson('/api/v1/org/members?permission_level=super_admin&page_size=10');
        $filtered->assertOk();
        $this->assertSame(3, $filtered->json('total'));

        $byPhone = $this->withHeaders($this->headers($company->id, 21))
            ->getJson('/api/v1/org/members?keyword=13800000022');
        $byPhone->assertOk();
        $this->assertSame(0, $byPhone->json('total'));
        Http::assertNotSent(function ($request): bool {
            return str_contains($request->url(), 'search-mobile');
        });

        $byName = $this->withHeaders($this->headers($company->id, 21))
            ->getJson('/api/v1/org/members?keyword=Employee%20B');
        $byName->assertOk();
        $this->assertSame(1, $byName->json('total'));
        $this->assertSame('Employee B', $byName->json('items.0.display_name'));

        $tree = $this->withHeaders($this->headers($company->id, 21))
            ->getJson('/api/v1/org/depts/tree?include_member_count=1');
        $tree->assertOk();
        $node = $tree->json('items.0');
        $this->assertEqualsCanonicalizing(['id', 'parent_id', 'name', 'children'], array_keys($node));
        $this->assertArrayNotHasKey('member_count', $node);
        $this->assertSame('Root', $node['name']);

        foreach ([
            '/api/v1/org/members/stats',
            '/api/v1/org/members/export',
            '/api/v1/org/members/import-template',
            '/api/v1/org/members/'.$other->id.'/transfers',
        ] as $path) {
            $this->withHeaders($this->headers($company->id, 21))
                ->get($path)
                ->assertStatus(403)
                ->assertJsonPath('message', self::DENIED);
        }
    }

    public function test_super_admin_keeps_management_fields_and_company_scope(): void
    {
        $company = $this->company();
        $otherCompany = $this->company();
        $dept = $this->dept($company->id, 'Root');
        $member = $this->iam($company->id, 22, IamUser::PERMISSION_EMPLOYEE, 'Employee B', 'E002', 'other@example.com', $dept->id);
        $this->iam($company->id, 23, IamUser::PERMISSION_SUPER_ADMIN, 'Super', 'E003', null, $dept->id);
        $this->link($company->id, (int) $member->id, (int) $dept->id, true);
        $foreign = $this->iam($otherCompany->id, 41, IamUser::PERMISSION_EMPLOYEE, 'Foreign', 'F001', 'foreign@example.com');

        $list = $this->withHeaders($this->headers($company->id, 23))
            ->getJson('/api/v1/org/members?page=1&page_size=10');
        $list->assertOk();
        $this->assertSame(2, $list->json('total'));
        $names = array_column($list->json('items'), 'display_name');
        $this->assertNotContains('Foreign', $names);
        $row = collect($list->json('items'))->firstWhere('user_id', 22);
        $this->assertSame('13800000022', $row['mobile']);
        $this->assertSame('other@example.com', $row['email']);
        $this->assertSame('employee', $row['permission_level']);
        $this->assertTrue($row['wechat_bound']);
        $this->assertArrayHasKey('weixin_oa_openid', $row);
        $this->assertArrayHasKey('has_transfer_history', $row);
        $this->assertArrayHasKey('is_creator', $row);
        $this->assertArrayHasKey('is_dept_head', $row['departments'][0]);

        $byPhone = $this->withHeaders($this->headers($company->id, 23))
            ->getJson('/api/v1/org/members?keyword=13800000022');
        $byPhone->assertOk();
        $this->assertSame(1, $byPhone->json('total'));

        $byRole = $this->withHeaders($this->headers($company->id, 23))
            ->getJson('/api/v1/org/members?permission_level=super_admin');
        $byRole->assertOk();
        $this->assertSame(1, $byRole->json('total'));
        $this->assertSame('Super', $byRole->json('items.0.display_name'));

        $tree = $this->withHeaders($this->headers($company->id, 23))
            ->getJson('/api/v1/org/depts/tree?include_member_count=1');
        $tree->assertOk();
        $this->assertSame(1, $tree->json('items.0.member_count'));
        $this->assertArrayHasKey('company_id', $tree->json('items.0'));

        $this->withHeaders($this->headers($company->id, 23))
            ->getJson('/api/v1/org/members/stats')
            ->assertOk()
            ->assertJsonPath('total', 2);

        $this->withHeaders($this->headers($company->id, 23))
            ->get('/api/v1/org/members/export')
            ->assertOk();

        $this->withHeaders($this->headers($company->id, 23))
            ->get('/api/v1/org/members/import-template')
            ->assertOk();

        $this->withHeaders($this->headers($company->id, 23))
            ->getJson('/api/v1/org/members/'.$member->id.'/transfers')
            ->assertOk()
            ->assertJsonPath('total', 0);

        $this->assertNotNull(IamUser::query()->find($foreign->id));
    }

    public function test_admin_with_internal_org_edit_sees_management_fields(): void
    {
        $company = $this->company();
        $dept = $this->dept($company->id, 'Root');
        $admin = $this->iam($company->id, 31, IamUser::PERMISSION_ADMIN, 'Admin', 'A001', null, $dept->id);
        $member = $this->iam($company->id, 22, IamUser::PERMISSION_EMPLOYEE, 'Employee B', 'E002', 'other@example.com', $dept->id);
        $this->link($company->id, (int) $member->id, (int) $dept->id, true);
        $this->grantInternalOrgEdit($company->id, (int) $admin->id);

        $list = $this->withHeaders($this->headers($company->id, 31))
            ->getJson('/api/v1/org/members?page_size=10');
        $list->assertOk();
        $row = collect($list->json('items'))->firstWhere('user_id', 22);
        $this->assertSame('13800000022', $row['mobile']);
    }

    private function company(): Company
    {
        return Company::query()->create([
            'name' => 'Directory Co',
            'code' => 'DIR-'.uniqid(),
            'provision_status' => 'ready',
        ]);
    }

    private function dept(int $companyId, string $name): OrgDept
    {
        return OrgDept::query()->create([
            'company_id' => $companyId,
            'parent_id' => null,
            'name' => $name,
            'sort_order' => 0,
            'status' => 1,
            'path' => '/',
            'depth' => 0,
        ]);
    }

    private function iam(
        int $companyId,
        int $userId,
        string $level,
        string $name,
        string $employeeNo,
        ?string $email,
        ?int $deptId = null
    ): IamUser {
        return IamUser::query()->create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'display_name' => $name,
            'employee_no' => $employeeNo,
            'email' => $email,
            'permission_level' => $level,
            'primary_dept_id' => $deptId,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
    }

    private function link(int $companyId, int $iamUserId, int $deptId, bool $head): void
    {
        OrgUserDept::query()->create([
            'company_id' => $companyId,
            'iam_user_id' => $iamUserId,
            'dept_id' => $deptId,
            'is_primary' => true,
            'is_dept_head' => $head,
        ]);
    }

    private function grantInternalOrgEdit(int $companyId, int $iamUserId): void
    {
        $group = AdminPermGroup::query()->create([
            'company_id' => $companyId,
            'domain' => 'cloud',
            'name' => 'org-admins',
            'status' => 1,
        ]);
        AdminPermGroupMember::query()->create([
            'company_id' => $companyId,
            'group_id' => $group->id,
            'iam_user_id' => $iamUserId,
        ]);
        AdminPermGroupItem::query()->create([
            'company_id' => $companyId,
            'group_id' => $group->id,
            'perm_key' => 'internalOrg',
            'access_level' => 'edit',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function headers(int $companyId, int $userId): array
    {
        return [
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ];
    }

    private function createTenantTables(): void
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

        Schema::connection($conn)->create('iam_user', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->string('employee_no', 32)->nullable();
            $table->string('display_name', 64);
            $table->unsignedBigInteger('avatar_file_id')->nullable();
            $table->string('email', 128)->nullable();
            $table->string('permission_level', 16)->default('employee');
            $table->unsignedBigInteger('primary_dept_id')->nullable();
            $table->unsignedTinyInteger('employment_status')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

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

        Schema::connection($conn)->create('admin_perm_group', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('domain', 32);
            $table->string('name', 64);
            $table->integer('sort_order')->default(0);
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::connection($conn)->create('admin_perm_group_member', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('iam_user_id');
            $table->timestamps();
        });

        Schema::connection($conn)->create('admin_perm_group_item', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('group_id');
            $table->string('perm_key', 64);
            $table->string('access_level', 16)->default('none');
            $table->timestamps();
        });

        Schema::connection($conn)->create('org_member_transfer_log', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('iam_user_id');
            $table->unsignedBigInteger('user_id');
            $table->string('transfer_type', 16);
            $table->string('reason', 255)->nullable();
            $table->string('remark', 500)->nullable();
            $table->unsignedBigInteger('operated_by_user_id')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->json('snapshot_before')->nullable();
            $table->json('snapshot_after')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::connection($conn)->create('org_member_transfer_log_item', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('transfer_log_id');
            $table->string('action', 32);
            $table->unsignedBigInteger('dept_id')->nullable();
            $table->string('dept_name', 128)->nullable();
            $table->boolean('is_dept_head')->nullable();
            $table->boolean('is_primary')->nullable();
            $table->timestamp('created_at')->nullable();
        });
    }
}
