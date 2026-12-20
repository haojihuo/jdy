<?php

namespace Tests\Feature;

use App\Domain\Companies\CompanySubscriptionService;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionChangeLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CompanyStoreSubscriptionBootstrapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 0);
    }

    public function test_store_creates_trial_subscription_and_dual_writes_plan_id(): void
    {
        $response = $this->postJson('/api/v1/companies', [
            'name' => 'Sub Bootstrap Co',
            'code' => 'SUB-BOOT-001',
            'creator_user_id' => 42,
        ]);

        $response->assertCreated()
            ->assertJsonPath('plan_id', CompanySubscriptionService::PLAN_TRIAL);

        $companyId = (int) $response->json('id');

        $this->assertDatabaseHas('company_subscriptions', [
            'company_id' => $companyId,
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'is_current' => 1,
            'status' => CompanySubscription::STATUS_ACTIVE,
            'source' => CompanySubscription::SOURCE_REGISTER_DEFAULT,
        ]);

        $this->assertDatabaseHas('company_subscription_change_logs', [
            'company_id' => $companyId,
            'action' => CompanySubscriptionChangeLog::ACTION_ASSIGN,
            'to_plan_id' => CompanySubscriptionService::PLAN_TRIAL,
        ]);
    }

    public function test_store_trial_uses_dynamic_rules_snapshot_when_available(): void
    {
        config()->set('services.rules.url', 'http://rules.stub');

        Http::fake([
            'rules.stub/api/v1/plans/1' => Http::response([
                'id' => 1,
                'code' => 'TRIAL',
                'name' => 'Trial Template',
                'charge_mode' => 'free',
                'default_days' => 20,
                'grace_days' => 5,
                'status' => 1,
                'confirmed' => 1,
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/companies', [
            'name' => 'Dynamic Trial Co',
            'code' => 'SUB-BOOT-DYN',
            'creator_user_id' => 7,
        ]);

        $response->assertCreated()
            ->assertJsonPath('plan_id', CompanySubscriptionService::PLAN_TRIAL);

        $companyId = (int) $response->json('id');

        // Snapshot must reflect the rules template (20/5), not the hard-coded 15/3.
        $this->assertDatabaseHas('company_subscriptions', [
            'company_id' => $companyId,
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'is_current' => 1,
            'source' => CompanySubscription::SOURCE_REGISTER_DEFAULT,
            'plan_code' => 'TRIAL',
            'plan_name' => 'Trial Template',
            'default_days_snapshot' => 20,
            'grace_days_snapshot' => 5,
        ]);
    }

    public function test_store_trial_falls_back_to_defaults_when_rules_unavailable(): void
    {
        config()->set('services.rules.url', '');

        $response = $this->postJson('/api/v1/companies', [
            'name' => 'Fallback Trial Co',
            'code' => 'SUB-BOOT-FB',
            'creator_user_id' => 9,
        ]);

        $response->assertCreated();
        $companyId = (int) $response->json('id');

        $this->assertDatabaseHas('company_subscriptions', [
            'company_id' => $companyId,
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'default_days_snapshot' => 15,
            'grace_days_snapshot' => 3,
        ]);
    }

    public function test_store_with_explicit_plan_opens_that_subscription(): void
    {
        $response = $this->postJson('/api/v1/companies', [
            'name' => 'Custom Plan Co',
            'code' => 'SUB-BOOT-002',
            'plan_id' => 10,
        ]);

        $response->assertCreated()->assertJsonPath('plan_id', 10);
        $companyId = (int) $response->json('id');

        $this->assertDatabaseHas('company_subscriptions', [
            'company_id' => $companyId,
            'plan_id' => 10,
            'is_current' => 1,
            'source' => CompanySubscription::SOURCE_REGISTER_DEFAULT,
        ]);
    }

    public function test_store_platform_company_clears_plan_and_skips_subscription(): void
    {
        config()->set('service.platform_company_id', 1);

        Company::query()->delete();
        CompanySubscription::query()->delete();
        if (Schema::getConnection()->getDriverName() === 'sqlite') {
            DB::statement("DELETE FROM sqlite_sequence WHERE name='companies'");
        }

        $platform = $this->postJson('/api/v1/companies', [
            'name' => 'Platform Co',
            'code' => 'SUB-BOOT-PLATFORM',
        ]);

        $platform->assertCreated()
            ->assertJsonPath('id', 1)
            ->assertJsonPath('plan_id', null);

        $this->assertSame(0, CompanySubscription::query()->where('company_id', 1)->count());
    }
}
