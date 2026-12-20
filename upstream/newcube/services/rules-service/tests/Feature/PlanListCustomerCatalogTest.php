<?php

namespace Tests\Feature;

use App\Domain\Plans\PlanService;
use App\Models\Plan;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Plan list filters used by customer-manage tabs: status=1&confirmed=1&compact=1
 */
class PlanListCustomerCatalogTest extends TestCase
{
    private PlanService $service;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.default' => 'sqlite']);
        config(['database.connections.sqlite' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        Schema::create('plans', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64);
            $table->string('name', 100);
            $table->string('plan_type', 16)->default('account');
            $table->string('charge_mode', 16)->default('free');
            $table->string('price_type', 32)->default('free');
            $table->decimal('price', 12, 2)->default(0);
            $table->decimal('discount_price', 12, 2)->default(0);
            $table->integer('default_days')->default(0);
            $table->integer('grace_days')->default(0);
            $table->tinyInteger('status')->default(1);
            $table->tinyInteger('confirmed')->default(0);
            $table->tinyInteger('default_plan')->default(0);
            $table->integer('sort_order')->default(99);
            $table->string('description', 500)->nullable();
            $table->json('extra_json')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('plan_quotas', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('quota_key', 64);
            $table->bigInteger('quota_value')->default(0);
            $table->timestamps();
        });

        Schema::create('plan_features', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('plan_id');
            $table->string('feature_key', 64);
            $table->tinyInteger('enabled')->default(0);
            $table->json('config_json')->nullable();
            $table->timestamps();
        });

        $this->service = app(PlanService::class);
    }

    public function test_filters_enabled_and_confirmed_for_customer_tabs(): void
    {
        Plan::query()->create([
            'code' => 'TRIAL',
            'name' => 'Trial',
            'status' => 1,
            'confirmed' => 1,
            'sort_order' => 10,
        ]);
        Plan::query()->create([
            'code' => 'DRAFT',
            'name' => 'Draft',
            'status' => 1,
            'confirmed' => 0,
            'sort_order' => 5,
        ]);
        Plan::query()->create([
            'code' => 'OFF',
            'name' => 'Off',
            'status' => 0,
            'confirmed' => 1,
            'sort_order' => 1,
        ]);

        $rows = $this->service->list([
            'status' => 1,
            'confirmed' => 1,
            'compact' => true,
            'limit' => 200,
        ]);

        $this->assertCount(1, $rows);
        $this->assertSame('TRIAL', $rows->first()->code);
        $this->assertFalse($rows->first()->relationLoaded('quotas'));
    }

    public function test_http_index_accepts_confirmed_and_compact(): void
    {
        Plan::query()->create([
            'code' => 'A',
            'name' => 'A',
            'status' => 1,
            'confirmed' => 1,
            'sort_order' => 20,
        ]);
        Plan::query()->create([
            'code' => 'B',
            'name' => 'B',
            'status' => 1,
            'confirmed' => 0,
            'sort_order' => 10,
        ]);

        $response = $this->getJson('/api/v1/plans?status=1&confirmed=1&compact=1&limit=200');
        $response->assertOk();
        $this->assertCount(1, $response->json());
        $this->assertSame('A', $response->json('0.code'));
        $this->assertArrayNotHasKey('quotas', $response->json('0'));
    }
}
