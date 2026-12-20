<?php

namespace Tests\Feature;

use App\Domain\Org\OrgMemberService;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\OrgUserDept;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class OrgMemberStatsTest extends TestCase
{
    private OrgMemberService $service;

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
        config(['services.users.base_url' => 'http://users.test']);

        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $this->createTables();

        IamUser::query()->create([
            'company_id' => $this->companyId,
            'user_id' => 1,
            'display_name' => 'Super',
            'permission_level' => IamUser::PERMISSION_SUPER_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        IamUser::query()->create([
            'company_id' => $this->companyId,
            'user_id' => 2,
            'display_name' => 'Admin',
            'permission_level' => IamUser::PERMISSION_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        for ($i = 3; $i <= 5; $i++) {
            IamUser::query()->create([
                'company_id' => $this->companyId,
                'user_id' => $i,
                'display_name' => 'Employee '.$i,
                'permission_level' => IamUser::PERMISSION_EMPLOYEE,
                'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
            ]);
        }

        Http::fake([
            'http://users.test/api/v1/users/batch*' => Http::response([
                'items' => [
                    ['id' => 1, 'mobile' => '13800000001', 'wechat_bound' => false, 'member_status' => 'active'],
                    ['id' => 2, 'mobile' => '13800000002', 'wechat_bound' => true, 'member_status' => 'active'],
                    ['id' => 3, 'mobile' => '13800000003', 'wechat_bound' => false, 'member_status' => 'frozen'],
                    ['id' => 4, 'mobile' => '13800000004', 'wechat_bound' => false, 'member_status' => 'active'],
                    ['id' => 5, 'mobile' => '13800000005', 'wechat_bound' => false, 'member_status' => 'active'],
                ],
            ], 200),
        ]);

        $this->service = app(OrgMemberService::class);
    }

    public function test_stats_counts_all_roles_and_statuses(): void
    {
        $stats = $this->service->stats($this->companyId, null, null, null);

        $this->assertSame(5, $stats['total']);
        $this->assertSame(4, $stats['active_count']);
        $this->assertSame(1, $stats['frozen_count']);
        $this->assertSame(1, $stats['wechat_bound_count']);
        $this->assertSame(1, $stats['role_counts']['super_admin']);
        $this->assertSame(1, $stats['role_counts']['admin']);
        $this->assertSame(3, $stats['role_counts']['employee']);
    }

    private function createTables(): void
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;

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
    }
}
