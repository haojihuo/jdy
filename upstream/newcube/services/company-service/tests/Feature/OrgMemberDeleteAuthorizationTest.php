<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Tenant\AdminPermGroup;
use App\Models\Tenant\AdminPermGroupItem;
use App\Models\Tenant\AdminPermGroupMember;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\OrgUserDept;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrgMemberDeleteAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private const DENIED_MESSAGE = "\u{6CA1}\u{6709}\u{7EC4}\u{7EC7}\u{6210}\u{5458}\u{7BA1}\u{7406}\u{6743}\u{9650}";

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

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->create('iam_user', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('user_id');
            $table->string('employee_no', 32)->nullable();
            $table->string('display_name', 64);
            $table->string('email', 128)->nullable();
            $table->string('permission_level', 16)->default('employee');
            $table->unsignedBigInteger('primary_dept_id')->nullable();
            $table->unsignedTinyInteger('employment_status')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->create('org_user_dept', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('iam_user_id');
            $table->unsignedBigInteger('dept_id');
            $table->boolean('is_primary')->default(false);
            $table->boolean('is_dept_head')->default(false);
            $table->timestamp('joined_at')->nullable();
            $table->timestamps();
        });

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->create('admin_perm_group', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('domain', 32);
            $table->string('name', 64);
            $table->integer('sort_order')->default(0);
            $table->unsignedTinyInteger('status')->default(1);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->create('admin_perm_group_member', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('iam_user_id');
            $table->timestamps();
        });

        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->create('admin_perm_group_item', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('group_id');
            $table->string('perm_key', 64);
            $table->string('access_level', 16)->default('none');
            $table->timestamps();
        });

        $this->mock(TenantConnectionManager::class, function ($mock): void {
            $mock->shouldReceive('configureMysql')->andReturnNull();
        });
        $this->mock(TenantMysqlMigrationService::class, function ($mock): void {
            $mock->shouldReceive('ensureSchema')->andReturnNull();
        });
    }

    public function test_employee_cannot_delete_member_or_create_department(): void
    {
        $company = $this->company();
        $this->iam($company->id, 12, IamUser::PERMISSION_EMPLOYEE);
        $target = $this->iam($company->id, 270, IamUser::PERMISSION_EMPLOYEE);
        $this->linkDept($company->id, (int) $target->id, 3);

        $this->withHeaders($this->headers($company->id, 12))
            ->deleteJson('/api/v1/org/members/'.$target->id)
            ->assertStatus(403)
            ->assertJsonPath('message', self::DENIED_MESSAGE);

        $this->withHeaders($this->headers($company->id, 12))
            ->postJson('/api/v1/org/depts', ['name' => 'Denied'])
            ->assertStatus(403)
            ->assertJsonPath('message', self::DENIED_MESSAGE);

        $this->assertMemberRemains($target->id);
    }

    public function test_delete_without_user_header_is_rejected(): void
    {
        $company = $this->company();
        $target = $this->iam($company->id, 270, IamUser::PERMISSION_EMPLOYEE);
        $this->linkDept($company->id, (int) $target->id, 3);

        $this->withHeader('X-Company-Id', (string) $company->id)
            ->deleteJson('/api/v1/org/members/'.$target->id)
            ->assertStatus(422);

        $this->assertMemberRemains($target->id);
    }

    public function test_super_admin_deletes_only_the_target_member(): void
    {
        $company = $this->company();
        $this->iam($company->id, 11, IamUser::PERMISSION_SUPER_ADMIN);
        $target = $this->iam($company->id, 270, IamUser::PERMISSION_EMPLOYEE);
        $other = $this->iam($company->id, 271, IamUser::PERMISSION_EMPLOYEE);
        $this->linkDept($company->id, (int) $target->id, 3);
        $this->linkDept($company->id, (int) $other->id, 4);

        $this->withHeaders($this->headers($company->id, 11))
            ->deleteJson('/api/v1/org/members/'.$target->id)
            ->assertOk()
            ->assertJsonPath('message', "\u{5DF2}\u{5220}\u{9664}");

        $this->assertMemberRemoved($target->id);
        $this->assertMemberRemains($other->id);
    }

    public function test_creator_cannot_be_deleted(): void
    {
        $company = $this->company();
        $company->forceFill(['creator_user_id' => 270])->save();
        $this->iam($company->id, 11, IamUser::PERMISSION_SUPER_ADMIN);
        $creator = $this->iam($company->id, 270, IamUser::PERMISSION_SUPER_ADMIN);
        $this->linkDept($company->id, (int) $creator->id, 3);

        $this->withHeaders($this->headers($company->id, 11))
            ->deleteJson('/api/v1/org/members/'.$creator->id)
            ->assertStatus(409)
            ->assertJsonPath('message', "\u{4f01}\u{4e1a}\u{521b}\u{5efa}\u{4eba}\u{4e0d}\u{53ef}\u{5220}\u{9664}\u{ff0c}\u{8bf7}\u{5148}\u{8f6c}\u{8ba9}\u{521b}\u{5efa}\u{4eba}");

        $this->assertMemberRemains($creator->id);
    }

    public function test_admin_without_internal_org_edit_cannot_delete(): void
    {
        $company = $this->company();
        $this->iam($company->id, 15, IamUser::PERMISSION_ADMIN);
        $target = $this->iam($company->id, 270, IamUser::PERMISSION_EMPLOYEE);
        $this->linkDept($company->id, (int) $target->id, 3);

        $this->withHeaders($this->headers($company->id, 15))
            ->deleteJson('/api/v1/org/members/'.$target->id)
            ->assertStatus(403)
            ->assertJsonPath('message', self::DENIED_MESSAGE);

        $this->assertMemberRemains($target->id);
    }

    public function test_admin_with_internal_org_edit_deletes_only_the_target_member(): void
    {
        $company = $this->company();
        $admin = $this->iam($company->id, 13, IamUser::PERMISSION_ADMIN);
        $this->grantInternalOrgEdit($company->id, (int) $admin->id);
        $target = $this->iam($company->id, 270, IamUser::PERMISSION_EMPLOYEE);
        $other = $this->iam($company->id, 271, IamUser::PERMISSION_ADMIN);
        $this->linkDept($company->id, (int) $target->id, 3);
        $this->linkDept($company->id, (int) $other->id, 4);

        $this->withHeaders($this->headers($company->id, 13))
            ->deleteJson('/api/v1/org/members/'.$target->id)
            ->assertOk();

        $this->assertMemberRemoved($target->id);
        $this->assertMemberRemains($other->id);
    }

    private function company(): Company
    {
        return Company::query()->create([
            'name' => 'Org Delete Co',
            'code' => 'ORG-DEL-'.uniqid(),
            'provision_status' => 'ready',
        ]);
    }

    private function iam(int $companyId, int $userId, string $level): IamUser
    {
        return IamUser::query()->create([
            'company_id' => $companyId,
            'user_id' => $userId,
            'display_name' => 'user-'.$userId,
            'permission_level' => $level,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
    }

    private function linkDept(int $companyId, int $iamUserId, int $deptId): void
    {
        OrgUserDept::query()->create([
            'company_id' => $companyId,
            'iam_user_id' => $iamUserId,
            'dept_id' => $deptId,
            'is_primary' => true,
            'is_dept_head' => false,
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

    private function assertMemberRemains(int $iamUserId): void
    {
        $member = IamUser::withTrashed()->find($iamUserId);
        $this->assertNotNull($member);
        $this->assertNull($member->deleted_at);
        $this->assertSame(1, OrgUserDept::query()->where('iam_user_id', $iamUserId)->count());
    }

    private function assertMemberRemoved(int $iamUserId): void
    {
        $member = IamUser::withTrashed()->find($iamUserId);
        $this->assertNotNull($member);
        $this->assertNotNull($member->deleted_at);
        $this->assertSame(0, OrgUserDept::query()->where('iam_user_id', $iamUserId)->count());
    }
}
