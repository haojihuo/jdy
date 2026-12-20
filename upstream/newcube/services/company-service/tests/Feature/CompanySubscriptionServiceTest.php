<?php

namespace Tests\Feature;

use App\Domain\Companies\CompanySubscriptionService;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\CompanySubscriptionChangeLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CompanySubscriptionServiceTest extends TestCase
{
    use RefreshDatabase;

    private CompanySubscriptionService $service;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 999);
        $this->service = app(CompanySubscriptionService::class);
    }

    public function test_assign_default_trial_creates_current_row_and_log(): void
    {
        $company = $this->makeCompany();

        $row = $this->service->assignDefaultTrial((int) $company->id, 7, [
            'plan_name' => 'Trial Plan',
        ]);

        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->is_current);
        $this->assertSame(CompanySubscriptionService::PLAN_TRIAL, (int) $row->plan_id);
        $this->assertSame(CompanySubscription::STATUS_ACTIVE, $row->status);
        $this->assertSame(CompanySubscription::SOURCE_REGISTER_DEFAULT, $row->source);
        $this->assertSame(1, $this->service->countCompaniesForPlan(CompanySubscriptionService::PLAN_TRIAL));

        $this->assertDatabaseHas('company_subscription_change_logs', [
            'company_id' => $company->id,
            'action' => CompanySubscriptionChangeLog::ACTION_ASSIGN,
            'to_plan_id' => CompanySubscriptionService::PLAN_TRIAL,
        ]);
    }

    public function test_assign_default_trial_skips_platform_company(): void
    {
        $company = $this->makeCompany(['id' => 999]);

        $row = $this->service->assignDefaultTrial(999);

        $this->assertNull($row);
        $this->assertSame(0, CompanySubscription::query()->count());
    }

    public function test_assign_default_trial_is_idempotent(): void
    {
        $company = $this->makeCompany();
        $first = $this->service->assignDefaultTrial((int) $company->id);
        $second = $this->service->assignDefaultTrial((int) $company->id);

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertSame((int) $first->id, (int) $second->id);
        $this->assertSame(1, CompanySubscription::query()->where('is_current', 1)->count());
    }

    public function test_change_plan_moves_counts_between_plans(): void
    {
        $company = $this->makeCompany();
        $this->service->assignDefaultTrial((int) $company->id);

        $this->assertSame(1, $this->service->countCompaniesForPlan(1));
        $this->assertSame(0, $this->service->countCompaniesForPlan(10));

        $this->service->changePlan((int) $company->id, [
            'plan_id' => 10,
            'plan_code' => 'YE-TEST',
            'plan_name' => 'Ye Test',
            'default_days' => 15,
            'grace_days' => 3,
            'charge_mode' => 'free',
        ], CompanySubscription::SOURCE_MANUAL_CHANGE, 8, 'switch');

        $this->assertSame(0, $this->service->countCompaniesForPlan(1));
        $this->assertSame(1, $this->service->countCompaniesForPlan(10));

        $current = $this->service->getCurrent((int) $company->id);
        $this->assertNotNull($current);
        $this->assertSame(10, (int) $current->plan_id);
        $this->assertSame(1, CompanySubscription::query()->where('is_current', 1)->count());
        $this->assertSame(1, CompanySubscription::query()->where('status', CompanySubscription::STATUS_SUPERSEDED)->count());

        $grouped = $this->service->countCompaniesGroupedByPlan();
        $this->assertSame([10 => 1], $grouped);

        $this->assertDatabaseHas('company_subscription_change_logs', [
            'company_id' => $company->id,
            'action' => CompanySubscriptionChangeLog::ACTION_CHANGE,
            'from_plan_id' => 1,
            'to_plan_id' => 10,
            'from_status' => CompanySubscription::STATUS_ACTIVE,
        ]);
    }

    public function test_promote_after_first_cert_only_from_trial(): void
    {
        $company = $this->makeCompany();
        $this->service->assignDefaultTrial((int) $company->id);

        $promoted = $this->service->promoteAfterFirstCert((int) $company->id, 1, [
            'plan_name' => 'Free Verified',
        ]);

        $this->assertNotNull($promoted);
        $this->assertSame(CompanySubscriptionService::PLAN_FREE_VERIFIED, (int) $promoted->plan_id);
        $this->assertSame(CompanySubscription::SOURCE_CERT_UPGRADE, $promoted->source);

        $again = $this->service->promoteAfterFirstCert((int) $company->id);
        $this->assertSame((int) $promoted->id, (int) $again?->id);
        $this->assertSame(1, $this->service->countCompaniesForPlan(CompanySubscriptionService::PLAN_FREE_VERIFIED));
    }

    public function test_extend_period_writes_extend_or_shorten_log(): void
    {
        Carbon::setTestNow('2026-07-01 10:00:00');
        $company = $this->makeCompany();
        $row = $this->service->assignDefaultTrial((int) $company->id);
        $this->assertNotNull($row);

        $later = Carbon::parse('2026-09-01 10:00:00');
        $extended = $this->service->extendPeriod((int) $company->id, $later, null, 3, 'extend');
        $this->assertTrue($extended->expires_at?->equalTo($later));

        $this->assertDatabaseHas('company_subscription_change_logs', [
            'company_id' => $company->id,
            'action' => CompanySubscriptionChangeLog::ACTION_EXTEND,
        ]);

        $earlier = Carbon::parse('2026-08-01 10:00:00');
        $this->service->extendPeriod((int) $company->id, $earlier, null, 3, 'shorten');
        $this->assertDatabaseHas('company_subscription_change_logs', [
            'company_id' => $company->id,
            'action' => CompanySubscriptionChangeLog::ACTION_SHORTEN,
        ]);

        Carbon::setTestNow();
    }

    public function test_extend_period_syncs_status_when_expires_in_past(): void
    {
        Carbon::setTestNow('2026-07-17 12:00:00');
        $company = $this->makeCompany();
        $this->service->assignDefaultTrial((int) $company->id);

        $past = Carbon::parse('2026-06-01 00:00:00');
        $row = $this->service->extendPeriod((int) $company->id, $past, $past, 3, 'force expire');

        $this->assertSame(CompanySubscription::STATUS_EXPIRED, $row->status);

        $future = Carbon::parse('2026-08-01 00:00:00');
        $revived = $this->service->extendPeriod((int) $company->id, $future, null, 3, 'revive');
        $this->assertSame(CompanySubscription::STATUS_ACTIVE, $revived->status);

        // In grace window: expires past, grace still ahead
        $expires = Carbon::parse('2026-07-10 00:00:00');
        $grace = Carbon::parse('2026-07-20 00:00:00');
        $graceRow = $this->service->extendPeriod((int) $company->id, $expires, $grace, 3, 'grace');
        $this->assertSame(CompanySubscription::STATUS_GRACE, $graceRow->status);

        Carbon::setTestNow();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeCompany(array $overrides = []): Company
    {
        $attrs = array_merge([
            'name' => 'Test Co',
            'code' => 'co_'.uniqid(),
            'status' => 'active',
        ], $overrides);

        if (isset($attrs['id'])) {
            $id = (int) $attrs['id'];
            unset($attrs['id']);
            /** @var Company $company */
            $company = Company::query()->forceCreate(array_merge($attrs, ['id' => $id]));

            return $company->refresh();
        }

        /** @var Company $company */
        $company = Company::query()->create($attrs);

        return $company->refresh();
    }
}
