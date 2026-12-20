<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Tenant\AdminPermGroup;
use App\Models\Tenant\AdminPermGroupItem;
use App\Models\Tenant\AdminPermGroupMember;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WeixinAccessTest extends TestCase
{
    use RefreshDatabase;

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
    }

    public function test_super_admin_can_open_wechat_service(): void
    {
        $company = $this->company();
        $this->iam($company->id, 11, IamUser::PERMISSION_SUPER_ADMIN);

        $this->withHeaders($this->headers($company->id, 11))
            ->getJson('/api/v1/weixin/access')
            ->assertOk()
            ->assertJsonPath('access', 'edit');

        $this->withHeaders($this->headers($company->id, 11))
            ->getJson('/api/v1/weixin/config')
            ->assertOk()
            ->assertJsonPath('company_id', $company->id);
    }

    public function test_employee_is_hidden_and_blocked(): void
    {
        $company = $this->company();
        $this->iam($company->id, 12, IamUser::PERMISSION_EMPLOYEE);

        $this->withHeaders($this->headers($company->id, 12))
            ->getJson('/api/v1/weixin/access')
            ->assertOk()
            ->assertJsonPath('access', 'none');

        $this->withHeaders($this->headers($company->id, 12))
            ->getJson('/api/v1/weixin/config')
            ->assertStatus(403);
    }

    public function test_admin_without_checkbox_is_blocked(): void
    {
        $company = $this->company();
        $this->iam($company->id, 15, IamUser::PERMISSION_ADMIN);

        $this->withHeaders($this->headers($company->id, 15))
            ->getJson('/api/v1/weixin/access')
            ->assertOk()
            ->assertJsonPath('access', 'none');

        $this->withHeaders($this->headers($company->id, 15))
            ->putJson('/api/v1/weixin/config', ['appid' => 'wx_denied'])
            ->assertStatus(403);
    }

    public function test_admin_with_edit_checkbox_can_open(): void
    {
        $company = $this->company();
        $iam = $this->iam($company->id, 13, IamUser::PERMISSION_ADMIN);
        $this->grant($company->id, (int) $iam->id, 'edit');

        $this->withHeaders($this->headers($company->id, 13))
            ->getJson('/api/v1/weixin/access')
            ->assertOk()
            ->assertJsonPath('access', 'edit');

        $this->withHeaders($this->headers($company->id, 13))
            ->getJson('/api/v1/weixin/config')
            ->assertOk();
    }

    public function test_admin_view_level_does_not_grant_entry(): void
    {
        $company = $this->company();
        $iam = $this->iam($company->id, 14, IamUser::PERMISSION_ADMIN);
        $this->grant($company->id, (int) $iam->id, 'view');

        $this->withHeaders($this->headers($company->id, 14))
            ->getJson('/api/v1/weixin/access')
            ->assertOk()
            ->assertJsonPath('access', 'none');
    }

    public function test_direct_call_without_user_keeps_legacy_config_read(): void
    {
        $company = Company::query()->create([
            'name' => 'Weixin Legacy Co',
            'code' => 'WX-ACC-LEGACY',
        ]);

        $this->withHeader('X-Company-Id', (string) $company->id)
            ->getJson('/api/v1/weixin/config')
            ->assertOk()
            ->assertJsonPath('company_id', $company->id);

        $this->withHeader('X-Company-Id', (string) $company->id)
            ->getJson('/api/v1/weixin/access')
            ->assertOk()
            ->assertJsonPath('access', 'none');
    }

    private function company(): Company
    {
        return Company::query()->create([
            'name' => 'Weixin Access Co',
            'code' => 'WX-ACC-'.uniqid(),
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
            'domain' => 'cloud',
            'name' => 'admins',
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
            'perm_key' => 'wechatService',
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
