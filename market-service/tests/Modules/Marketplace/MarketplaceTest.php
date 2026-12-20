<?php

namespace Tests\Modules\Marketplace;

use App\Modules\Core\Contracts\SplitGateway;
use App\Modules\Core\Services\Features;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Service\Ms2Fakes;
use Tests\TestCase;

/** MS2 · Marketplace：默认关；进件 → 平台审核；sale_mode 切换走双人审核；SplitGateway 永远 FEATURE_DISABLED（不接真实分账） */
class MarketplaceTest extends TestCase
{
    use Ms2Fakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
        $this->seller(7);
    }

    public function test_default_off_and_split_gateway_null(): void
    {
        $this->postJson('/api/v1/market/partner/marketplace/onboarding', [], $this->gw(70))->assertStatus(403)->assertJsonPath('data.feature', 'marketplace');
        Features::override(['marketplace' => true]);
        try {
            app(SplitGateway::class)->split(['order_no' => 'MO1']);
            $this->fail('应当拒绝');
        } catch (MarketException $e) {
            $this->assertSame('FEATURE_DISABLED', $e->errorCode);
        }
    }

    public function test_onboarding_and_switch_with_dual_review(): void
    {
        Features::override(['marketplace' => true]);
        [$pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $this->postJson('/api/v1/market/partner/marketplace/switch-requests', ['product_id' => $pid, 'to_mode' => 'MARKETPLACE', 'reason' => '自己开票'], $this->gw(70))
            ->assertStatus(409);
        $this->postJson('/api/v1/market/partner/marketplace/onboarding', ['entity_name' => '某某科技有限公司', 'credit_code' => '91110000MA01ABCD2X', 'invoice_kind' => 'VAT_SPECIAL',
            'contact_name' => '李四', 'contact_phone' => '13900000000'], $this->gw(70))->assertOk()->assertJsonPath('data.status', 'SUBMITTED');
        $this->postJson('/api/v1/market/admin/marketplace/onboardings/7/review', ['decision' => 'approve'], $this->admin())->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $no = $this->postJson('/api/v1/market/partner/marketplace/switch-requests', ['product_id' => $pid, 'to_mode' => 'MARKETPLACE', 'reason' => '自己开票'], $this->gw(70))
            ->assertOk()->json('data.request_no');
        $this->seller(8);
        $this->postJson('/api/v1/market/partner/marketplace/switch-requests', ['product_id' => $pid, 'to_mode' => 'MARKETPLACE', 'reason' => 'x'], $this->gw(80))->assertStatus(404);
        $id = $this->postJson("/api/v1/market/admin/marketplace/switch-requests/$no/review", ['decision' => 'approve', 'reason' => '资质齐全'], $this->admin(900))->assertOk()->json('data.dual_review_id');
        $this->assertSame('RESALE', DB::table('mkt_products')->where('id', $pid)->value('sale_mode'));
        $this->postJson("/api/v1/market/admin/dual-reviews/$id/approve", [], $this->admin(901))->assertOk();
        $this->assertSame('MARKETPLACE', DB::table('mkt_products')->where('id', $pid)->value('sale_mode'));
        $this->assertSame('APPROVED', DB::table('mkx_switch_requests')->where('request_no', $no)->value('status'));
    }
}
