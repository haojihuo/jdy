<?php

namespace Tests\Feature;

use App\Domain\Companies\CompanySubscriptionService;
use App\Domain\CompanyCert\CompanyCertService;
use App\Models\Company;
use App\Models\CompanyCertApplication;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionChangeLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

class CompanyCertPromoteSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private CompanyCertService $cert;

    private CompanySubscriptionService $subscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 0);
        $this->cert = app(CompanyCertService::class);
        $this->subscriptions = app(CompanySubscriptionService::class);
    }

    public function test_first_cert_promotes_trial_subscription_and_dual_writes_plan_id(): void
    {
        $company = Company::query()->create([
            'name' => 'Cert Promote Co',
            'code' => 'CERT-PROMOTE-001',
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'status' => 'active',
        ]);
        $this->subscriptions->assignDefaultTrial((int) $company->id);

        $updated = $this->invokePromote($company->fresh(), CompanyCertApplication::ACTION_FIRST_CERT);

        $this->assertSame(CompanySubscriptionService::PLAN_FREE_VERIFIED, (int) $updated->plan_id);

        $current = $this->subscriptions->getCurrent((int) $company->id);
        $this->assertNotNull($current);
        $this->assertSame(CompanySubscriptionService::PLAN_FREE_VERIFIED, (int) $current->plan_id);
        $this->assertSame(CompanySubscription::SOURCE_CERT_UPGRADE, $current->source);

        $this->assertDatabaseHas('company_subscription_change_logs', [
            'company_id' => $company->id,
            'action' => CompanySubscriptionChangeLog::ACTION_CHANGE,
            'from_plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'to_plan_id' => CompanySubscriptionService::PLAN_FREE_VERIFIED,
        ]);
    }

    public function test_first_cert_does_not_overwrite_non_trial_plan(): void
    {
        $company = Company::query()->create([
            'name' => 'Custom Plan Co',
            'code' => 'CERT-PROMOTE-002',
            'plan_id' => 10,
            'status' => 'active',
        ]);
        $this->subscriptions->assign((int) $company->id, [
            'plan_id' => 10,
            'plan_code' => 'CUSTOM',
            'default_days' => 0,
            'grace_days' => 0,
        ]);

        $updated = $this->invokePromote($company->fresh(), CompanyCertApplication::ACTION_FIRST_CERT);

        $this->assertSame(10, (int) $updated->plan_id);
        $current = $this->subscriptions->getCurrent((int) $company->id);
        $this->assertSame(10, (int) $current?->plan_id);
    }

    public function test_update_info_does_not_change_plan(): void
    {
        $company = Company::query()->create([
            'name' => 'No Promote Co',
            'code' => 'CERT-PROMOTE-003',
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'status' => 'active',
        ]);
        $this->subscriptions->assignDefaultTrial((int) $company->id);

        $updated = $this->invokePromote($company->fresh(), CompanyCertApplication::ACTION_UPDATE_INFO);

        $this->assertSame(CompanySubscriptionService::PLAN_TRIAL, (int) $updated->plan_id);
        $current = $this->subscriptions->getCurrent((int) $company->id);
        $this->assertSame(CompanySubscriptionService::PLAN_TRIAL, (int) $current?->plan_id);
    }

    private function invokePromote(Company $company, string $action): Company
    {
        $method = new ReflectionMethod(CompanyCertService::class, 'promotePlanAfterFirstCert');
        $method->setAccessible(true);

        /** @var Company $result */
        $result = $method->invoke($this->cert, $company, $action);

        return $result;
    }
}
