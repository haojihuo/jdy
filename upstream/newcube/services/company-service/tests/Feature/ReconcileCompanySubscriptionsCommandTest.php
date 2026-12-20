<?php

namespace Tests\Feature;

use App\Domain\Companies\CompanySubscriptionService;
use App\Models\Company;
use App\Models\CompanySubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReconcileCompanySubscriptionsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 999);
    }

    public function test_reports_missing_subscription_and_fix_backfills(): void
    {
        $company = Company::query()->create([
            'name' => 'Missing Sub',
            'code' => 'RECON-001',
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'status' => 'active',
        ]);

        $this->artisan('company:reconcile-subscriptions')
            ->assertSuccessful();

        $this->assertSame(0, CompanySubscription::query()->count());

        $this->artisan('company:reconcile-subscriptions', ['--fix' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('company_subscriptions', [
            'company_id' => $company->id,
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'is_current' => 1,
        ]);
    }

    public function test_fix_syncs_companies_plan_id_to_subscription(): void
    {
        $company = Company::query()->create([
            'name' => 'Mismatch Co',
            'code' => 'RECON-002',
            'plan_id' => 1,
            'status' => 'active',
        ]);

        app(CompanySubscriptionService::class)->assign((int) $company->id, [
            'plan_id' => 10,
            'default_days' => 0,
            'grace_days' => 0,
        ]);

        $this->artisan('company:reconcile-subscriptions', ['--fix' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('companies', [
            'id' => $company->id,
            'plan_id' => 10,
        ]);
    }

    public function test_multi_current_fails(): void
    {
        $company = Company::query()->create([
            'name' => 'Multi Current',
            'code' => 'RECON-003',
            'plan_id' => 1,
            'status' => 'active',
        ]);

        CompanySubscription::query()->create([
            'company_id' => $company->id,
            'plan_id' => 1,
            'is_current' => 1,
            'status' => CompanySubscription::STATUS_ACTIVE,
            'source' => CompanySubscription::SOURCE_SYSTEM_MIGRATE,
            'started_at' => now(),
            'default_days_snapshot' => 0,
            'grace_days_snapshot' => 0,
        ]);
        CompanySubscription::query()->create([
            'company_id' => $company->id,
            'plan_id' => 2,
            'is_current' => 1,
            'status' => CompanySubscription::STATUS_ACTIVE,
            'source' => CompanySubscription::SOURCE_SYSTEM_MIGRATE,
            'started_at' => now(),
            'default_days_snapshot' => 0,
            'grace_days_snapshot' => 0,
        ]);

        $this->artisan('company:reconcile-subscriptions')
            ->assertFailed();
    }
}
