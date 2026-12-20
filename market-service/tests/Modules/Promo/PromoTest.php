<?php

namespace Tests\Modules\Promo;

use App\Modules\Core\Services\Features;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PromoTest extends TestCase
{
    public function test_campaign_switches_and_flash_price(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 10000]);
        $this->postJson('/api/v1/market/admin/promo/campaigns', ['kind' => 'FLASH_SALE', 'name' => '限时'], $this->admin())->assertStatus(403)->assertJsonPath('data.feature', 'flash_sale');
        Features::override(['flash_sale' => true]);
        $this->postJson('/api/v1/market/admin/promo/campaigns', ['kind' => 'FLASH_SALE', 'name' => '限时', 'items' => [['sku_id' => $sid, 'promo_price_cents' => 20000]]], $this->admin())->assertStatus(422);
        $id = $this->postJson('/api/v1/market/admin/promo/campaigns', ['kind' => 'FLASH_SALE', 'name' => '限时', 'items' => [['sku_id' => $sid, 'promo_price_cents' => 7000]]], $this->admin())
            ->assertOk()->json('data.id');
        $this->postJson("/api/v1/market/admin/promo/campaigns/{$id}/activate", [], $this->admin())->assertOk()->assertJsonPath('data.status', 'ACTIVE');
        $this->postJson("/api/v1/market/admin/promo/campaigns/{$id}/activate", [], $this->admin())->assertStatus(409);
        $q = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid]]], $this->gw(5))->assertOk()->json('data');
        $this->assertSame(7000, $q['totals']['pay_cents']);
        $this->postJson('/api/v1/market/admin/promo/campaigns', ['kind' => 'COUPON', 'name' => '券'], $this->gw(5))->assertStatus(403);
    }

    public function test_coupon_claim_limits(): void
    {
        Features::override(['coupon' => true]);
        $id = (int) DB::table('mkc_campaigns')->insertGetId(['code' => 'C1', 'kind' => 'COUPON', 'name' => '券', 'status' => 'ACTIVE', 'rules' => json_encode(['type' => 'AMOUNT', 'value' => 100, 'per_company_limit' => 1, 'total' => 1]), 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/api/v1/market/coupons/campaigns/{$id}/claim", [], $this->gw(5))->assertOk();
        $this->postJson("/api/v1/market/coupons/campaigns/{$id}/claim", [], $this->gw(5))->assertStatus(409);
        $this->postJson("/api/v1/market/coupons/campaigns/{$id}/claim", [], $this->gw(6))->assertStatus(409);
        $this->getJson('/api/v1/market/coupons/mine', $this->gw(6))->assertOk()->assertJsonPath('data.total', 0);
        Features::override(['coupon' => false]);
        $this->postJson("/api/v1/market/coupons/campaigns/{$id}/claim", [], $this->gw(7))->assertStatus(403);
    }
}
