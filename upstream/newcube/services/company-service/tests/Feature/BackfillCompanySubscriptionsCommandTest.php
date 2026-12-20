<?php

namespace Tests\Feature;

use App\Domain\Companies\CompanySubscriptionService;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionChangeLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BackfillCompanySubscriptionsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 999);
    }

    public function test_dry_run_does_not_write(): void
    {
        Company::query()->create([
            'name' => 'Legacy Co',
            'code' => 'LEGACY-001',
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'status' => 'active',
        ]);

        $this->artisan('company:backfill-subscriptions')
            ->assertSuccessful();

        $this->assertSame(0, CompanySubscription::query()->count());
    }

    public function test_apply_backfills_and_is_idempotent(): void
    {
        $company = Company::query()->create([
            'name' => 'Legacy Co 2',
            'code' => 'LEGACY-002',
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'status' => 'active',
            'registered_at' => now()->subDays(3),
        ]);

        $this->artisan('company:backfill-subscriptions', ['--apply' => true])
            ->assertSuccessful();

        $this->assertDatabaseHas('company_subscriptions', [
            'company_id' => $company->id,
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'is_current' => 1,
            'source' => CompanySubscription::SOURCE_SYSTEM_MIGRATE,
        ]);
        $this->assertDatabaseHas('company_subscription_change_logs', [
            'company_id' => $company->id,
            'action' => CompanySubscriptionChangeLog::ACTION_MIGRATE,
            'to_plan_id' => CompanySubscriptionService::PLAN_TRIAL,
        ]);

        $this->artisan('company:backfill-subscriptions', ['--apply' => true])
            ->assertSuccessful();

        $this->assertSame(1, CompanySubscription::query()->where('company_id', $company->id)->count());
    }

    public function test_skips_platform_company(): void
    {
        config()->set('service.platform_company_id', 1);

        /** @var Company $company */
        $company = Company::query()->forceCreate([
            'id' => 1,
            'name' => 'Platform',
            'code' => 'LEGACY-PLATFORM',
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'status' => 'active',
        ]);

        $this->artisan('company:backfill-subscriptions', [
            '--apply' => true,
            '--company' => [(string) $company->id],
        ])->assertSuccessful();

        $this->assertSame(0, CompanySubscription::query()->where('company_id', 1)->count());
    }
}
