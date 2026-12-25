<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 2026-12-23 起对外卖的四档：只按年卖，月付下架 */
class CatalogPricesTest extends TestCase
{
    protected bool $fixedCatalog = false;

    public function test_current_prices_and_quotas(): void
    {
        $this->assertSame(
            ['BASIC_YEAR' => 198000, 'FLAGSHIP_YEAR' => 980000, 'PRO_YEAR' => 580000],
            DB::table('skus')->where('status', 1)->orderBy('code')->pluck('price_cents', 'code')->map(fn ($v) => (int) $v)->all(),
        );
        $q = fn (string $e) => DB::table('edition_quotas')->where('edition_code', $e)->whereIn('meter_key', ['max_employees', 'max_cube_systems', 'storage_mb'])
            ->orderBy('meter_key')->pluck('limit_value')->map(fn ($v) => (int) $v)->all();
        $this->assertSame([[2, 5, 1024], [10, 20, 5120], [30, 50, 20480], [50, 100, 51200]], array_map($q, ['FREE', 'BASIC', 'PRO', 'FLAGSHIP']));
        $this->assertSame([200, 1500, 5000, 10000], array_map(fn ($e) => (int) DB::table('point_monthly')->where('edition_code', $e)->value('points'), ['FREE', 'BASIC', 'PRO', 'FLAGSHIP']));
    }

    public function test_month_is_off_sale_and_year_can_be_bought(): void
    {
        $this->postJson('/api/v1/billing/quote', ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'], $this->gw(5))->assertStatus(422);
        $this->fund(5, 198000);
        $q = $this->postJson('/api/v1/billing/quote', ['type' => 'NEW', 'sku_code' => 'BASIC_YEAR'], $this->gw(5))
            ->assertOk()->assertJsonPath('data.payable_cents', 198000)->json('data.quote_id');
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q], $this->gw(5))->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'PAID');
        $this->assertDatabaseHas('subscriptions', ['company_id' => 5, 'edition_code' => 'BASIC']);
    }
}
