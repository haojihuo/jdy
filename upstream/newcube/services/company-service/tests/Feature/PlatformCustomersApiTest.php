<?php

namespace Tests\Feature;

use App\Domain\Companies\CompanySubscriptionService;
use App\Domain\CompanyCert\CompanyCertStatusResolver;
use App\Models\Company;
use App\Models\CompanyCertProfile;
use App\Models\CompanyContract;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionChangeLog;
use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantConnectionManager;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PlatformCustomersApiTest extends TestCase
{
    use RefreshDatabase;

    private CompanySubscriptionService $subscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 999);
        $this->subscriptions = app(CompanySubscriptionService::class);
    }

    public function test_plan_counts_and_list_filter_by_plan_id(): void
    {
        $a = Company::query()->create([
            'name' => 'Alpha Co',
            'code' => 'CUST-A',
            'plan_id' => 1,
            'status' => 'active',
            'contact' => 'alice',
        ]);
        $b = Company::query()->create([
            'name' => 'Beta Co',
            'code' => 'CUST-B',
            'plan_id' => 10,
            'status' => 'active',
        ]);
        Company::query()->create([
            'name' => 'Gamma No Sub',
            'code' => 'CUST-C',
            'plan_id' => null,
            'status' => 'active',
        ]);

        $this->subscriptions->assignDefaultTrial((int) $a->id);
        $this->subscriptions->assign((int) $b->id, [
            'plan_id' => 10,
            'plan_code' => 'YE-TEST',
            'plan_name' => 'Ye Test',
            'default_days' => 15,
            'grace_days' => 3,
            'charge_mode' => 'free',
        ]);

        CompanyCertProfile::query()->create([
            'company_id' => $a->id,
            'credit_code' => '91110000MA01234567',
            'employee_count' => 0,
        ]);

        $counts = $this->getJson('/api/v1/platform/customers/plan-counts');
        $counts->assertOk()
            ->assertJsonPath('total_companies', 3)
            ->assertJsonPath('plan_counts.1', 1)
            ->assertJsonPath('plan_counts.10', 1);

        $all = $this->getJson('/api/v1/platform/customers?limit=50');
        $all->assertOk();
        $this->assertSame(3, (int) $all->json('total'));
        // Tenant not ready → org summary defaults (design: 待设置 / 0 / 0).
        $all->assertJsonPath('items.0.super_admin_name', null)
            ->assertJsonPath('items.0.admin_count', 0)
            ->assertJsonPath('items.0.employee_count', 0);

        $filtered = $this->getJson('/api/v1/platform/customers?plan_id=10');
        $filtered->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.company_id', $b->id)
            ->assertJsonPath('items.0.plan_id', 10)
            ->assertJsonPath('items.0.plan_code', 'YE-TEST');

        $kw = $this->getJson('/api/v1/platform/customers?keyword=Alpha');
        $kw->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.certification_status', CompanyCertStatusResolver::CERT_CERTIFIED);
    }

    public function test_resolve_names_looks_up_requested_ids_without_list_enrichment(): void
    {
        $company = Company::query()->create([
            'name' => 'Northwind Trading',
            'code' => 'CUST-NORTHWIND',
            'status' => 'active',
        ]);

        $this->postJson('/api/v1/platform/customers/resolve-names', [
            'company_ids' => [$company->id, 999999],
            'keyword' => 'wind Trad',
        ])
            ->assertOk()
            ->assertExactJson([
                'items' => [[
                    'company_id' => (int) $company->id,
                    'company_name' => 'Northwind Trading',
                ]],
                'keyword_matched' => true,
            ]);

        $this->postJson('/api/v1/platform/customers/resolve-names', [
            'company_ids' => ['not-an-id'],
        ])->assertUnprocessable();
    }

    public function test_list_includes_org_summary_when_tenant_ready(): void
    {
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

        $this->mock(TenantConnectionManager::class, function ($mock): void {
            $mock->shouldReceive('configureMysql')->andReturnNull();
        });

        $company = Company::query()->create([
            'name' => 'Org Ready Co',
            'code' => 'CUST-ORG',
            'plan_id' => 1,
            'status' => 'active',
            'provision_status' => 'ready',
        ]);
        $this->subscriptions->assignDefaultTrial((int) $company->id);

        IamUser::query()->create([
            'company_id' => $company->id,
            'user_id' => 11,
            'display_name' => 'admin',
            'permission_level' => IamUser::PERMISSION_SUPER_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        IamUser::query()->create([
            'company_id' => $company->id,
            'user_id' => 12,
            'display_name' => 'Mgr A',
            'permission_level' => IamUser::PERMISSION_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        IamUser::query()->create([
            'company_id' => $company->id,
            'user_id' => 13,
            'display_name' => 'Mgr B',
            'permission_level' => IamUser::PERMISSION_ADMIN,
            'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
        ]);
        for ($i = 0; $i < 3; $i++) {
            IamUser::query()->create([
                'company_id' => $company->id,
                'user_id' => 20 + $i,
                'display_name' => 'Staff '.$i,
                'permission_level' => IamUser::PERMISSION_EMPLOYEE,
                'employment_status' => IamUser::EMPLOYMENT_ACTIVE,
            ]);
        }

        $this->getJson('/api/v1/platform/customers?keyword=Org Ready')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.super_admin_name', 'admin')
            ->assertJsonPath('items.0.admin_count', 2)
            ->assertJsonPath('items.0.employee_count', 3);
    }

    public function test_excludes_platform_company_from_counts_and_list(): void
    {
        config()->set('service.platform_company_id', 1);

        /** @var Company $platform */
        $platform = Company::query()->forceCreate([
            'id' => 1,
            'name' => 'Platform',
            'code' => 'PLATFORM',
            'plan_id' => 1,
            'status' => 'active',
        ]);
        $normal = Company::query()->create([
            'name' => 'Normal',
            'code' => 'NORMAL-1',
            'plan_id' => 1,
            'status' => 'active',
        ]);

        CompanySubscription::query()->create([
            'company_id' => $platform->id,
            'plan_id' => 1,
            'is_current' => 1,
            'status' => CompanySubscription::STATUS_ACTIVE,
            'source' => CompanySubscription::SOURCE_SYSTEM_MIGRATE,
            'started_at' => now(),
            'default_days_snapshot' => 15,
            'grace_days_snapshot' => 3,
        ]);
        $this->subscriptions->assignDefaultTrial((int) $normal->id);

        $counts = $this->getJson('/api/v1/platform/customers/plan-counts');
        $counts->assertOk()
            ->assertJsonPath('total_companies', 1)
            ->assertJsonPath('plan_counts.1', 1);

        $list = $this->getJson('/api/v1/platform/customers');
        $list->assertOk()->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.company_id', $normal->id);
    }

    public function test_change_plan_updates_subscription_and_dual_writes_plan_id(): void
    {
        $company = Company::query()->create([
            'name' => 'Switch Co',
            'code' => 'CUST-SWITCH',
            'plan_id' => 1,
            'status' => 'active',
        ]);
        $this->subscriptions->assignDefaultTrial((int) $company->id);

        $res = $this->postJson('/api/v1/platform/customers/'.$company->id.'/change-plan', [
            'plan_id' => 10,
            'plan_code' => 'YE-TEST',
            'plan_name' => 'Ye Test',
            'default_days' => 15,
            'grace_days' => 3,
            'charge_mode' => 'free',
            'remark' => 'ops switch',
            'operator_user_id' => 8,
        ]);

        $res->assertOk()
            ->assertJsonPath('company_id', $company->id)
            ->assertJsonPath('plan_id', 10)
            ->assertJsonPath('subscription.plan_id', 10)
            ->assertJsonPath('subscription.plan_code', 'YE-TEST')
            ->assertJsonPath('subscription.source', CompanySubscription::SOURCE_MANUAL_CHANGE)
            ->assertJsonPath('subscription.operator_user_id', 8);

        $this->assertSame(10, (int) $company->refresh()->plan_id);
        $this->assertSame(0, $this->subscriptions->countCompaniesForPlan(1));
        $this->assertSame(1, $this->subscriptions->countCompaniesForPlan(10));

        $same = $this->postJson('/api/v1/platform/customers/'.$company->id.'/change-plan', [
            'plan_id' => 10,
            'plan_code' => 'YE-TEST',
            'plan_name' => 'Ye Test',
        ]);
        $same->assertStatus(422)->assertJsonPath('message', 'company already on this plan');

        $metaOnly = $this->postJson('/api/v1/platform/customers/'.$company->id.'/change-plan', [
            'plan_id' => 10,
            'plan_code' => 'YE-TEST',
            'plan_name' => 'Ye Test',
            'remark' => '客户类型：合作伙伴；付款状态：未付款',
            'operator_user_id' => 8,
        ]);
        $metaOnly->assertOk()
            ->assertJsonPath('company_id', $company->id)
            ->assertJsonPath('plan_id', 10)
            ->assertJsonPath('subscription.plan_id', 10);

        $this->assertDatabaseHas('company_subscription_change_logs', [
            'company_id' => $company->id,
            'action' => 'change',
            'from_plan_id' => 10,
            'to_plan_id' => 10,
            'remark' => '客户类型：合作伙伴；付款状态：未付款',
        ]);
    }

    public function test_change_plan_rejects_platform_and_missing_company(): void
    {
        config()->set('service.platform_company_id', 1);
        Company::query()->forceCreate([
            'id' => 1,
            'name' => 'Platform',
            'code' => 'PLATFORM',
            'plan_id' => null,
            'status' => 'active',
        ]);

        $this->postJson('/api/v1/platform/customers/1/change-plan', [
            'plan_id' => 10,
            'plan_code' => 'YE-TEST',
        ])->assertStatus(422)->assertJsonPath('message', 'platform company cannot change plan');

        $this->postJson('/api/v1/platform/customers/99999/change-plan', [
            'plan_id' => 10,
        ])->assertStatus(404)->assertJsonPath('message', 'company not found');
    }

    public function test_change_logs_returns_paginated_history_and_filters_by_action(): void
    {
        $company = Company::query()->create([
            'name' => 'Log Co',
            'code' => 'CUST-LOG',
            'plan_id' => 1,
            'status' => 'active',
        ]);
        $this->subscriptions->assignDefaultTrial((int) $company->id);

        $this->postJson('/api/v1/platform/customers/'.$company->id.'/change-plan', [
            'plan_id' => 10,
            'plan_code' => 'YE-TEST',
            'plan_name' => 'Ye Test',
            'default_days' => 15,
            'grace_days' => 3,
            'charge_mode' => 'free',
        ])->assertOk();

        $this->postJson('/api/v1/platform/customers/'.$company->id.'/extend-period', [
            'expires_at' => now()->addDays(60)->toDateString(),
            'adjust_reason' => 'ops',
        ])->assertOk();

        $logs = $this->getJson('/api/v1/platform/customers/'.$company->id.'/change-logs');
        $logs->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('items.0.company_id', $company->id)
            ->assertJsonPath('items.0.action', CompanySubscriptionChangeLog::ACTION_EXTEND);

        $assignOnly = $this->getJson('/api/v1/platform/customers/'.$company->id.'/change-logs?action=assign');
        $assignOnly->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.action', CompanySubscriptionChangeLog::ACTION_ASSIGN);

        $this->getJson('/api/v1/platform/customers/'.$company->id.'/change-logs?action=nope')
            ->assertStatus(422);
    }

    public function test_plan_counts_subscription_status_uses_dates_not_stale_status(): void
    {
        Carbon::setTestNow('2026-07-17 12:00:00');

        $expiredLike = Company::query()->create([
            'name' => 'Stale Active Co',
            'code' => 'CUST-STALE',
            'plan_id' => 1,
            'status' => 'active',
        ]);
        $graceLike = Company::query()->create([
            'name' => 'Grace Co',
            'code' => 'CUST-GRACE',
            'plan_id' => 1,
            'status' => 'active',
        ]);
        $active = Company::query()->create([
            'name' => 'Active Co',
            'code' => 'CUST-OK',
            'plan_id' => 1,
            'status' => 'active',
        ]);

        // Stored status still "active", but period already ended → count as expired.
        CompanySubscription::query()->create([
            'company_id' => $expiredLike->id,
            'plan_id' => 1,
            'plan_code' => 'TRIAL',
            'plan_name' => 'Trial',
            'is_current' => 1,
            'status' => CompanySubscription::STATUS_ACTIVE,
            'source' => CompanySubscription::SOURCE_SYSTEM_MIGRATE,
            'started_at' => Carbon::parse('2026-05-01'),
            'expires_at' => Carbon::parse('2026-06-01'),
            'grace_ends_at' => Carbon::parse('2026-06-04'),
            'default_days_snapshot' => 15,
            'grace_days_snapshot' => 3,
        ]);
        CompanySubscription::query()->create([
            'company_id' => $graceLike->id,
            'plan_id' => 1,
            'plan_code' => 'TRIAL',
            'plan_name' => 'Trial',
            'is_current' => 1,
            'status' => CompanySubscription::STATUS_ACTIVE,
            'source' => CompanySubscription::SOURCE_SYSTEM_MIGRATE,
            'started_at' => Carbon::parse('2026-07-01'),
            'expires_at' => Carbon::parse('2026-07-10'),
            'grace_ends_at' => Carbon::parse('2026-07-20'),
            'default_days_snapshot' => 15,
            'grace_days_snapshot' => 3,
        ]);
        CompanySubscription::query()->create([
            'company_id' => $active->id,
            'plan_id' => 1,
            'plan_code' => 'TRIAL',
            'plan_name' => 'Trial',
            'is_current' => 1,
            'status' => CompanySubscription::STATUS_ACTIVE,
            'source' => CompanySubscription::SOURCE_SYSTEM_MIGRATE,
            'started_at' => Carbon::parse('2026-07-01'),
            'expires_at' => Carbon::parse('2026-08-01'),
            'grace_ends_at' => Carbon::parse('2026-08-04'),
            'default_days_snapshot' => 15,
            'grace_days_snapshot' => 3,
        ]);

        $counts = $this->getJson('/api/v1/platform/customers/plan-counts');
        $counts->assertOk()
            ->assertJsonPath('subscription_status_counts.active', 1)
            ->assertJsonPath('subscription_status_counts.grace', 1)
            ->assertJsonPath('subscription_status_counts.expired', 1);

        Carbon::setTestNow();
    }

    public function test_change_plan_paid_auto_creates_contract_and_list_aggregates_status(): void
    {
        $company = Company::query()->create([
            'name' => 'Paid Switch Co',
            'code' => 'CUST-PAID-SW',
            'plan_id' => 1,
            'status' => 'active',
        ]);
        $this->subscriptions->assignDefaultTrial((int) $company->id);

        $res = $this->postJson('/api/v1/platform/customers/'.$company->id.'/change-plan', [
            'plan_id' => 20,
            'plan_code' => 'PAID-A',
            'plan_name' => 'Paid A',
            'default_days' => 365,
            'grace_days' => 7,
            'charge_mode' => 'paid',
            'payment_status' => 'partial',
            'remark' => 'ops paid switch',
            'operator_user_id' => 9,
        ]);

        $res->assertOk()
            ->assertJsonPath('plan_id', 20)
            ->assertJsonPath('contract.status', 'active')
            ->assertJsonPath('contract.payment_status', 'partial')
            ->assertJsonPath('contract.source', CompanyContract::SOURCE_PLAN_CHANGE_AUTO)
            ->assertJsonPath('contract.plan_id', 20)
            ->assertJsonPath('contract.plan_name', 'Paid A')
            ->assertJsonPath('contract.operator_user_id', 9);
        $this->assertIsArray($res->json('contract'));

        $this->assertDatabaseHas('company_contracts', [
            'company_id' => $company->id,
            'plan_id' => 20,
            'status' => 'active',
            'payment_status' => 'partial',
            'source' => CompanyContract::SOURCE_PLAN_CHANGE_AUTO,
        ]);

        $list = $this->getJson('/api/v1/platform/customers?keyword=Paid%20Switch');
        $list->assertOk()
            ->assertJsonPath('items.0.company_id', $company->id)
            ->assertJsonPath('items.0.contract_status', 'active')
            ->assertJsonPath('items.0.payment_status', 'partial');
    }

    public function test_change_plan_free_does_not_auto_create_contract(): void
    {
        $company = Company::query()->create([
            'name' => 'Free Switch Co',
            'code' => 'CUST-FREE-SW',
            'plan_id' => 1,
            'status' => 'active',
        ]);
        $this->subscriptions->assignDefaultTrial((int) $company->id);

        $res = $this->postJson('/api/v1/platform/customers/'.$company->id.'/change-plan', [
            'plan_id' => 30,
            'plan_code' => 'FREE-B',
            'plan_name' => 'Free B',
            'default_days' => 15,
            'grace_days' => 3,
            'charge_mode' => 'free',
            'payment_status' => 'paid',
            'remark' => 'ops free switch',
        ]);

        $res->assertOk()->assertJsonPath('plan_id', 30);
        $this->assertNull($res->json('contract'));

        $this->assertSame(0, CompanyContract::query()->where('company_id', $company->id)->count());
    }

    public function test_change_plan_rejects_certified_scope_for_uncertified_company(): void
    {
        $company = Company::query()->create([
            'name' => 'Uncertified Co',
            'code' => 'CUST-UNCERT',
            'plan_id' => 1,
            'status' => 'active',
        ]);
        $this->subscriptions->assignDefaultTrial((int) $company->id);

        $rejected = $this->postJson('/api/v1/platform/customers/'.$company->id.'/change-plan', [
            'plan_id' => 10,
            'plan_code' => 'YE-TEST',
            'plan_name' => 'Ye Test',
            'default_days' => 15,
            'grace_days' => 3,
            'charge_mode' => 'free',
            'certification_scope' => "\u{5df2}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}",
            'remark' => 'should not save',
        ]);

        $rejected->assertStatus(422)->assertJsonPath(
            'message',
            "\u{8be5}\u{5957}\u{9910}\u{4ec5}\u{9002}\u{7528}\u{4e8e}\u{5df2}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}",
        );
        $this->assertSame(1, (int) $company->refresh()->plan_id);

        $samePlan = $this->postJson('/api/v1/platform/customers/'.$company->id.'/change-plan', [
            'plan_id' => 1,
            'remark' => 'meta only',
            'certification_scope' => "\u{5df2}\u{8ba4}\u{8bc1}\u{4f01}\u{4e1a}",
        ]);
        $samePlan->assertOk()->assertJsonPath('plan_id', 1);
    }
}
