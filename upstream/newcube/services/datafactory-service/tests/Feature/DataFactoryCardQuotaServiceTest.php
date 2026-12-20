<?php

namespace Tests\Feature;

use App\Models\DfFlow;
use App\Services\Plan\DataFactoryCardQuotaExceededException;
use App\Services\Plan\DataFactoryCardQuotaService;
use App\Services\Plan\PlanQuotaUnavailableException;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DataFactoryCardQuotaServiceTest extends TestCase
{
    use RefreshDatabase;

    private DataFactoryCardQuotaService $service;

    protected function setUp(): void
    {
        parent::setUp();

        config(['datafactory.company_url' => 'http://company.stub']);

        $this->replaceCompanyQuotaHttpFake([
            'company_id' => 7,
            'plan_id' => 10,
            'unlimited' => false,
            'limits' => [
                'data_factory_cards' => 2,
            ],
        ]);

        $this->service = app(DataFactoryCardQuotaService::class);
    }

    /**
     * TestCase 默认 unlimited fake 先注册且先命中；换新 Factory 后再 stub，限额才能生效。
     *
     * @param  array<string, mixed>  $payload
     */
    private function replaceCompanyQuotaHttpFake(array $payload): void
    {
        $factory = new Factory($this->app->make(Dispatcher::class));
        $this->app->instance(Factory::class, $factory);
        Http::swap($factory);
        Http::fake([
            'company.stub/api/v1/internal/plan-quota-limits*' => Http::response($payload, 200),
        ]);
    }

    public function test_skips_when_company_id_missing(): void
    {
        $this->service->assertCanCreateCard(null);
        $this->service->assertCanCreateCard(0);
        $this->assertTrue(true);
    }

    public function test_allows_when_under_limit(): void
    {
        DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => 7,
            'flow_code' => 'f1',
            'flow_name' => 'Flow 1',
            'flow_type' => 'etl',
            'status' => 1,
        ]);

        $this->service->assertCanCreateCard(7);
        $this->assertTrue(true);
    }

    public function test_rejects_when_limit_reached(): void
    {
        DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => 7,
            'flow_code' => 'f1',
            'flow_name' => 'Flow 1',
            'flow_type' => 'etl',
            'status' => 1,
        ]);
        DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => 7,
            'flow_code' => 'f2',
            'flow_name' => 'Flow 2',
            'flow_type' => 'etl',
            'status' => 1,
        ]);

        try {
            $this->service->assertCanCreateCard(7);
            $this->fail('expected DataFactoryCardQuotaExceededException');
        } catch (DataFactoryCardQuotaExceededException $e) {
            $this->assertSame(2, $e->used);
            $this->assertSame(2, $e->limit);
            $this->assertStringContainsString(
                "\u{6570}\u{636E}\u{6D41}\u{6570}\u{91CF}\u{5DF2}\u{8FBE}\u{5230}\u{5F53}\u{524D}\u{5957}\u{9910}\u{4E0A}\u{9650}\u{FF08}2\u{4E2A}\u{FF09}",
                $e->getMessage()
            );
        }
    }

    public function test_does_not_count_other_company_flows(): void
    {
        DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => 8,
            'flow_code' => 'other',
            'flow_name' => 'Other',
            'flow_type' => 'etl',
            'status' => 1,
        ]);
        DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => 8,
            'flow_code' => 'other2',
            'flow_name' => 'Other 2',
            'flow_type' => 'etl',
            'status' => 1,
        ]);

        $this->service->assertCanCreateCard(7);
        $this->assertTrue(true);
    }

    public function test_fails_closed_when_company_unavailable(): void
    {
        config(['datafactory.company_url' => '']);

        $this->expectException(PlanQuotaUnavailableException::class);
        $this->service->assertCanCreateCard(7);
    }

    public function test_usage_reports_can_create_false_when_full(): void
    {
        DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => 7,
            'flow_code' => 'f1',
            'flow_name' => 'Flow 1',
            'flow_type' => 'etl',
            'status' => 1,
        ]);
        DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => 7,
            'flow_code' => 'f2',
            'flow_name' => 'Flow 2',
            'flow_type' => 'etl',
            'status' => 1,
        ]);

        $usage = $this->service->usage(7);
        $this->assertFalse($usage['can_create']);
        $this->assertSame(2, $usage['used']);
        $this->assertSame(2, $usage['limit']);
        $this->assertNotNull($usage['message']);
    }

    public function test_http_quota_endpoint(): void
    {
        DfFlow::query()->create([
            'app_id' => 1,
            'company_id' => 7,
            'flow_code' => 'f1',
            'flow_name' => 'Flow 1',
            'flow_type' => 'etl',
            'status' => 1,
        ]);

        $this->replaceCompanyQuotaHttpFake([
            'company_id' => 7,
            'plan_id' => 10,
            'unlimited' => false,
            'limits' => [
                'data_factory_cards' => 1,
            ],
        ]);

        $this->withHeaders(['X-Company-Id' => '7'])
            ->getJson('/api/v1/flows/quota')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.used', 1)
            ->assertJsonPath('data.limit', 1)
            ->assertJsonPath('data.can_create', false);
    }
}
