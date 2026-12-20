<?php

namespace Tests\Feature;

use App\Domain\Org\CompanyRoleQuotaService;
use App\Domain\Org\OrgMemberQuotaExceededException;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class CompanyRoleQuotaServiceTest extends TestCase
{
    use RefreshDatabase;

    private CompanyRoleQuotaService $service;

    private int $companyId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.'.TenantConnectionManager::MYSQL_CONNECTION => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        config(['services.rules.url' => 'http://rules.stub']);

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

        $company = Company::query()->create([
            'name' => 'Quota Co',
            'code' => 'QUOTA-1',
            'plan_id' => 10,
            'status' => 'active',
        ]);
        $this->companyId = (int) $company->id;

        CompanySubscription::query()->create([
            'company_id' => $this->companyId,
            'plan_id' => 10,
            'plan_code' => 'FREE',
            'plan_name' => 'Free Plan',
            'is_current' => 1,
            'status' => CompanySubscription::STATUS_ACTIVE,
            'source' => CompanySubscription::SOURCE_SYSTEM_MIGRATE,
            'started_at' => now(),
            'default_days_snapshot' => 30,
            'grace_days_snapshot' => 7,
        ]);

        Http::fake([
            'rules.stub/api/v1/plans/10' => Http::response([
                'id' => 10,
                'code' => 'FREE',
                'name' => 'Free Plan',
                'quotas' => [
                    ['quota_key' => 'max_super_admins', 'quota_value' => 1],
                    ['quota_key' => 'max_admins', 'quota_value' => 2],
                    ['quota_key' => 'max_employees', 'quota_value' => 3],
                ],
            ], 200),
        ]);

        $this->service = app(CompanyRoleQuotaService::class);
    }

    public function test_allows_when_under_limit(): void
    {
        IamUser::query()->create([
            'company_id' => $this->companyId,
            'user_id' => 1,
            'display_name' => 'Admin 1',
            'permission_level' => IamUser::PERMISSION_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);

        $this->service->assertCanOccupyRole($this->companyId, IamUser::PERMISSION_ADMIN);
        $this->assertTrue(true);
    }

    public function test_rejects_when_admin_limit_reached(): void
    {
        IamUser::query()->create([
            'company_id' => $this->companyId,
            'user_id' => 1,
            'display_name' => 'Admin 1',
            'permission_level' => IamUser::PERMISSION_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        IamUser::query()->create([
            'company_id' => $this->companyId,
            'user_id' => 2,
            'display_name' => 'Admin 2',
            'permission_level' => IamUser::PERMISSION_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);

        try {
            $this->service->assertCanOccupyRole($this->companyId, IamUser::PERMISSION_ADMIN);
            $this->fail('expected OrgMemberQuotaExceededException');
        } catch (OrgMemberQuotaExceededException $e) {
            $this->assertSame(IamUser::PERMISSION_ADMIN, $e->role);
            $this->assertSame(2, $e->used);
            $this->assertSame(2, $e->limit);
            $this->assertStringContainsString("\u{7BA1}\u{7406}\u{5458}\u{4EBA}\u{6570}\u{5DF2}\u{8FBE}\u{5230}\u{5F53}\u{524D}\u{5957}\u{9910}\u{4E0A}\u{9650}\u{FF08}2\u{4EBA}\u{FF09}", $e->getMessage());
        }
    }

    public function test_exclude_iam_user_allows_keeping_existing_seat(): void
    {
        $admin = IamUser::query()->create([
            'company_id' => $this->companyId,
            'user_id' => 1,
            'display_name' => 'Admin 1',
            'permission_level' => IamUser::PERMISSION_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        IamUser::query()->create([
            'company_id' => $this->companyId,
            'user_id' => 2,
            'display_name' => 'Admin 2',
            'permission_level' => IamUser::PERMISSION_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);

        // Editing admin#1 while still admin: exclude self → used becomes 1 < 2.
        $this->service->assertCanOccupyRole(
            $this->companyId,
            IamUser::PERMISSION_ADMIN,
            (int) $admin->id
        );
        $this->assertTrue(true);
    }

    public function test_soft_deleted_members_do_not_occupy_seats(): void
    {
        $gone = IamUser::query()->create([
            'company_id' => $this->companyId,
            'user_id' => 1,
            'display_name' => 'Gone',
            'permission_level' => IamUser::PERMISSION_SUPER_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        $gone->delete();

        $this->service->assertCanOccupyRole($this->companyId, IamUser::PERMISSION_SUPER_ADMIN);
        $this->assertTrue(true);
    }

    public function test_fails_closed_when_rules_unavailable(): void
    {
        config(['services.rules.url' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("\u{65E0}\u{6CD5}\u{83B7}\u{53D6}\u{5957}\u{9910}\u{4EBA}\u{5458}\u{6743}\u{76CA}\u{914D}\u{7F6E}");
        $this->service->assertCanOccupyRole($this->companyId, IamUser::PERMISSION_EMPLOYEE);
    }

    public function test_platform_company_is_exempt_from_role_quota(): void
    {
        config(['service.platform_company_id' => $this->companyId]);
        config(['services.rules.url' => '']);

        IamUser::query()->create([
            'company_id' => $this->companyId,
            'user_id' => 1,
            'display_name' => 'Super 1',
            'permission_level' => IamUser::PERMISSION_SUPER_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        IamUser::query()->create([
            'company_id' => $this->companyId,
            'user_id' => 2,
            'display_name' => 'Super 2',
            'permission_level' => IamUser::PERMISSION_SUPER_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);

        // Already at/over max_super_admins=1 and rules unavailable — platform still allowed.
        $this->service->assertCanOccupyRole($this->companyId, IamUser::PERMISSION_SUPER_ADMIN);
        $this->assertTrue(true);
    }
}
