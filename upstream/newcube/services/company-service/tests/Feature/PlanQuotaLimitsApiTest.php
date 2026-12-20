<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanySubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PlanQuotaLimitsApiTest extends TestCase
{
    use RefreshDatabase;

    private int $companyId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.rules.url' => 'http://rules.stub']);

        $company = Company::query()->create([
            'name' => 'Quota Limits Co',
            'code' => 'QL-1',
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
                    ['quota_key' => 'data_factory_cards', 'quota_value' => 3],
                    ['quota_key' => 'max_cube_systems', 'quota_value' => 2],
                ],
            ], 200),
        ]);
    }

    public function test_returns_requested_limits(): void
    {
        $res = $this->getJson(
            '/api/v1/internal/plan-quota-limits?keys=data_factory_cards,max_cube_systems',
            ['X-Company-Id' => (string) $this->companyId]
        );

        $res->assertOk()
            ->assertJsonPath('company_id', $this->companyId)
            ->assertJsonPath('plan_id', 10)
            ->assertJsonPath('unlimited', false)
            ->assertJsonPath('limits.data_factory_cards', 3)
            ->assertJsonPath('limits.max_cube_systems', 2);
    }

    public function test_requires_company_header(): void
    {
        $this->getJson('/api/v1/internal/plan-quota-limits?keys=data_factory_cards')
            ->assertStatus(422);
    }

    public function test_requires_keys(): void
    {
        $this->getJson(
            '/api/v1/internal/plan-quota-limits',
            ['X-Company-Id' => (string) $this->companyId]
        )->assertStatus(422);
    }

    public function test_fails_when_rules_unavailable(): void
    {
        config(['services.rules.url' => '']);

        $this->getJson(
            '/api/v1/internal/plan-quota-limits?keys=data_factory_cards',
            ['X-Company-Id' => (string) $this->companyId]
        )->assertStatus(503);
    }
}
