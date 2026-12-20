<?php

namespace Tests\Feature;

use App\Domain\SystemApps\SystemAppService;
use App\Models\Company;
use App\Models\Tenant\AdminPermGroup;
use App\Models\Tenant\AdminPermGroupItem;
use App\Models\Tenant\AdminPermGroupMember;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use App\Services\Tenant\TenantMysqlMigrationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FormDesignerMaintainAccessTest extends TestCase
{
    use RefreshDatabase;

    private const DENIED = "\u{6CA1}\u{6709}\u{8868}\u{5355}\u{8BBE}\u{8BA1}\u{5668}\u{7EF4}\u{62A4}\u{6743}\u{9650}";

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
            $table->string('remark', 255)->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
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
        $this->mock(SystemAppService::class, function ($mock): void {
            $mock->shouldReceive('find')->andReturn(null);
        });
    }

    public function test_super_admin_can_maintain_without_checkbox(): void
    {
        $company = $this->company();
        $this->iam($company->id, 11, IamUser::PERMISSION_SUPER_ADMIN);

        $this->withHeaders($this->headers($company->id, 11))
            ->getJson('/api/v1/form-designer/maintain-access')
            ->assertOk()
            ->assertJsonPath('access', 'edit');

        $this->withHeaders($this->headers($company->id, 11))
            ->postJson('/api/v1/system-apps/9/columns', ['node_type' => 'form'])
            ->assertStatus(404);
    }

    public function test_admin_without_checkbox_is_blocked(): void
    {
        $company = $this->company();
        $this->iam($company->id, 15, IamUser::PERMISSION_ADMIN);

        $this->withHeaders($this->headers($company->id, 15))
            ->getJson('/api/v1/form-designer/maintain-access')
            ->assertOk()
            ->assertJsonPath('access', 'none');

        $this->withHeaders($this->headers($company->id, 15))
            ->postJson('/api/v1/system-apps/9/columns', ['node_type' => 'form'])
            ->assertStatus(403)
            ->assertJsonPath('message', self::DENIED);

        $this->withHeaders($this->headers($company->id, 15))
            ->putJson('/api/v1/system-apps/9/columns/3/publish', ['scopes' => []])
            ->assertStatus(403)
            ->assertJsonPath('message', self::DENIED);

        $this->withHeaders($this->headers($company->id, 15))
            ->postJson('/api/v1/system-apps/9/columns/3/dashboard/definition', ['schema' => []])
            ->assertStatus(403);

        $this->withHeaders($this->headers($company->id, 15))
            ->postJson('/api/v1/system-apps/9/columns/3/aggregate/definition', ['schema' => []])
            ->assertStatus(403);
    }

    public function test_admin_with_edit_checkbox_passes_the_gate(): void
    {
        $company = $this->company();
        $iam = $this->iam($company->id, 13, IamUser::PERMISSION_ADMIN);
        $this->grant($company->id, (int) $iam->id, 'edit');

        $this->withHeaders($this->headers($company->id, 13))
            ->getJson('/api/v1/form-designer/maintain-access')
            ->assertOk()
            ->assertJsonPath('access', 'edit');

        $this->withHeaders($this->headers($company->id, 13))
            ->postJson('/api/v1/system-apps/9/columns', ['node_type' => 'form'])
            ->assertStatus(404);
    }

    public function test_employee_cannot_maintain_and_publish_read_stays_open(): void
    {
        $company = $this->company();
        $this->iam($company->id, 12, IamUser::PERMISSION_EMPLOYEE);

        $this->withHeaders($this->headers($company->id, 12))
            ->getJson('/api/v1/form-designer/maintain-access')
            ->assertOk()
            ->assertJsonPath('access', 'none');

        $denied = $this->withHeaders($this->headers($company->id, 12))
            ->putJson('/api/v1/system-apps/9/columns/3/publish', ['scopes' => []]);
        $denied->assertStatus(403)->assertJsonPath('message', self::DENIED);

        $read = $this->withHeaders($this->headers($company->id, 12))
            ->getJson('/api/v1/system-apps/9/columns/3/publish/effective-access');
        $this->assertNotSame(self::DENIED, $read->json('message'));
    }

    private function company(): Company
    {
        return Company::query()->create([
            'name' => 'Form Designer Co',
            'code' => 'FD-MAINT-'.uniqid(),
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

    private function grant(int $companyId, int $iamUserId, string $level): void
    {
        $group = AdminPermGroup::query()->create([
            'company_id' => $companyId,
            'domain' => 'basic',
            'name' => 'designers',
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
            'perm_key' => 'formDesignerMaintain',
            'access_level' => $level,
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
}
