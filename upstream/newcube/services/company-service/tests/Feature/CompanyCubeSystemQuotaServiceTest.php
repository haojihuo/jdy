<?php

namespace Tests\Feature;

use App\Domain\SystemApps\CompanyCubeSystemQuotaService;
use App\Domain\SystemApps\CubeSystemQuotaExceededException;
use App\Models\Company;
use App\Models\CompanySubscription;
use App\Models\Tenant\SystemApp;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class CompanyCubeSystemQuotaServiceTest extends TestCase
{
    use RefreshDatabase;

    private CompanyCubeSystemQuotaService $service;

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
        Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->create('system_apps', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 50);
            $table->string('icon', 512)->nullable();
            $table->string('code', 64)->nullable();
            $table->unsignedBigInteger('created_by_user_id')->nullable();
            $table->timestamps();
            $table->unique('code');
        });

        $company = Company::query()->create([
            'name' => 'Cube Quota Co',
            'code' => 'CUBE-Q-1',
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
                    ['quota_key' => 'max_cube_systems', 'quota_value' => 2],
                    ['quota_key' => 'data_factory_cards', 'quota_value' => 1],
                ],
            ], 200),
        ]);

        $this->service = app(CompanyCubeSystemQuotaService::class);
    }

    public function test_allows_when_under_limit(): void
    {
        SystemApp::query()->create([
            'name' => 'App 1',
            'code' => 'app_1',
            'created_by_user_id' => 1,
        ]);

        $this->service->assertCanCreateSystemApp($this->companyId);
        $this->assertTrue(true);
    }

    public function test_rejects_when_limit_reached(): void
    {
        SystemApp::query()->create([
            'name' => 'App 1',
            'code' => 'app_1',
            'created_by_user_id' => 1,
        ]);
        SystemApp::query()->create([
            'name' => 'App 2',
            'code' => 'app_2',
            'created_by_user_id' => 1,
        ]);

        try {
            $this->service->assertCanCreateSystemApp($this->companyId);
            $this->fail('expected CubeSystemQuotaExceededException');
        } catch (CubeSystemQuotaExceededException $e) {
            $this->assertSame(2, $e->used);
            $this->assertSame(2, $e->limit);
            $this->assertStringContainsString(
                "\u{7CFB}\u{7EDF}\u{6570}\u{91CF}\u{5DF2}\u{8FBE}\u{5230}\u{5F53}\u{524D}\u{5957}\u{9910}\u{4E0A}\u{9650}\u{FF08}2\u{4E2A}\u{FF09}",
                $e->getMessage()
            );
        }
    }

    public function test_rejects_when_limit_is_zero(): void
    {
        Http::fake([
            'rules.stub/api/v1/plans/10' => Http::response([
                'id' => 10,
                'code' => 'FREE',
                'name' => 'Free Plan',
                'quotas' => [
                    ['quota_key' => 'max_cube_systems', 'quota_value' => 0],
                ],
            ], 200),
        ]);

        try {
            $this->service->assertCanCreateSystemApp($this->companyId);
            $this->fail('expected CubeSystemQuotaExceededException');
        } catch (CubeSystemQuotaExceededException $e) {
            $this->assertSame(0, $e->used);
            $this->assertSame(0, $e->limit);
        }
    }

    public function test_fails_closed_when_rules_unavailable(): void
    {
        config(['services.rules.url' => '']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("\u{65E0}\u{6CD5}\u{83B7}\u{53D6}\u{5957}\u{9910}\u{7CFB}\u{7EDF}\u{5361}\u{7247}\u{6743}\u{76CA}\u{914D}\u{7F6E}");
        $this->service->assertCanCreateSystemApp($this->companyId);
    }

    public function test_fails_closed_when_company_has_no_plan(): void
    {
        CompanySubscription::query()->where('company_id', $this->companyId)->delete();
        Company::query()->where('id', $this->companyId)->update(['plan_id' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("\u{4F01}\u{4E1A}\u{672A}\u{7ED1}\u{5B9A}\u{5957}\u{9910}");
        $this->service->assertCanCreateSystemApp($this->companyId);
    }

    public function test_platform_company_is_exempt_from_quota(): void
    {
        config(['service.platform_company_id' => $this->companyId]);
        config(['services.rules.url' => '']);

        SystemApp::query()->create([
            'name' => 'App 1',
            'code' => 'app_1',
            'created_by_user_id' => 1,
        ]);
        SystemApp::query()->create([
            'name' => 'App 2',
            'code' => 'app_2',
            'created_by_user_id' => 1,
        ]);
        SystemApp::query()->create([
            'name' => 'App 3',
            'code' => 'app_3',
            'created_by_user_id' => 1,
        ]);

        // Already over max_cube_systems=2 and rules unavailable — platform still allowed.
        $this->service->assertCanCreateSystemApp($this->companyId);
        $this->assertTrue(true);
    }
}
