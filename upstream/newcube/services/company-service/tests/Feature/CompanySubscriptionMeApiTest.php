<?php

namespace Tests\Feature;

use App\Domain\Companies\CompanySubscriptionService;
use App\Models\Company;
use App\Models\CompanySubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CompanySubscriptionMeApiTest extends TestCase
{
    use RefreshDatabase;

    private CompanySubscriptionService $subscriptions;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('service.platform_company_id', 999);
        $this->subscriptions = app(CompanySubscriptionService::class);
    }

    public function test_me_returns_active_snapshot(): void
    {
        $company = $this->makeCompany();
        $this->subscriptions->assignDefaultTrial((int) $company->id);

        $response = $this->withHeaders(['X-Company-Id' => (string) $company->id])
            ->getJson('/api/v1/companies/me/subscription');

        $response->assertOk()
            ->assertJsonPath('company_id', (int) $company->id)
            ->assertJsonPath('status', CompanySubscription::STATUS_ACTIVE)
            ->assertJsonPath('readonly', false)
            ->assertJsonPath('is_platform', false)
            ->assertJsonPath('plan_id', CompanySubscriptionService::PLAN_TRIAL);
    }

    public function test_me_returns_expired_readonly(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-07-27 12:00:00'));

        $company = $this->makeCompany();
        $this->subscriptions->assign((int) $company->id, [
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'plan_code' => 'TRIAL',
            'plan_name' => 'Trial',
            'started_at' => '2026-06-01 00:00:00',
            'expires_at' => '2026-06-16 00:00:00',
            'grace_ends_at' => '2026-06-19 00:00:00',
            'default_days' => 15,
            'grace_days' => 3,
            'charge_mode' => 'free',
        ]);

        $response = $this->withHeaders(['X-Company-Id' => (string) $company->id])
            ->getJson('/api/v1/companies/me/subscription');

        $response->assertOk()
            ->assertJsonPath('status', CompanySubscription::STATUS_EXPIRED)
            ->assertJsonPath('readonly', true);

        Carbon::setTestNow();
    }

    public function test_me_returns_grace_not_readonly(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-06-18 12:00:00'));

        $company = $this->makeCompany();
        $this->subscriptions->assign((int) $company->id, [
            'plan_id' => CompanySubscriptionService::PLAN_TRIAL,
            'plan_code' => 'TRIAL',
            'plan_name' => 'Trial',
            'started_at' => '2026-06-01 00:00:00',
            'expires_at' => '2026-06-16 00:00:00',
            'grace_ends_at' => '2026-06-19 00:00:00',
            'default_days' => 15,
            'grace_days' => 3,
            'charge_mode' => 'free',
        ]);

        $response = $this->withHeaders(['X-Company-Id' => (string) $company->id])
            ->getJson('/api/v1/companies/me/subscription');

        $response->assertOk()
            ->assertJsonPath('status', CompanySubscription::STATUS_GRACE)
            ->assertJsonPath('readonly', false);

        Carbon::setTestNow();
    }

    public function test_me_platform_company_is_never_readonly(): void
    {
        $this->makeCompany(['id' => 999, 'name' => 'Platform', 'code' => 'PLATFORM']);

        $response = $this->withHeaders(['X-Company-Id' => '999'])
            ->getJson('/api/v1/companies/me/subscription');

        $response->assertOk()
            ->assertJsonPath('is_platform', true)
            ->assertJsonPath('readonly', false)
            ->assertJsonPath('status', CompanySubscription::STATUS_ACTIVE);
    }

    public function test_me_requires_company_header(): void
    {
        $this->getJson('/api/v1/companies/me/subscription')
            ->assertStatus(422)
            ->assertJsonPath('message', "\u{8bf7}\u{6c42}\u{5934}\u{7f3a}\u{5c11}\u{4f01}\u{4e1a} ID");
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeCompany(array $overrides = []): Company
    {
        $attrs = array_merge([
            'name' => 'Sub Me Co',
            'code' => 'SUB-ME-'.uniqid(),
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
