<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 套餐赠品（product/15 MH8；K8）：平台给版本配赠送的市场应用 → 套餐订单付款后排一条投递给 market（幂等键 edition:{单号}）→
 * 套餐订单退款时按 market 给的已安装赠品目录价从可退额里扣，问不到 fail-closed 503；没配赠品的版本行为不变。
 */
class EditionGiftTest extends TestCase
{
    private function buyBasic(int $cid): string
    {
        $this->fund($cid, 39900);
        $q = $this->postJson('/api/v1/billing/quote', ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'], $this->gw($cid))->assertOk()->json('data.quote_id');
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q], $this->gw($cid))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => false], $this->gw($cid))->assertOk()->assertJsonPath('data.status', 'PAID');

        return $no;
    }

    public function test_admin_configures_gifts_and_paid_order_enqueues_delivery(): void
    {
        $this->putJson('/api/v1/billing/admin/editions', ['items' => [['code' => 'BASIC', 'market_gift_items' => [['product_code' => 'crm-lite'], ['qty' => 2]]]]], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_GIFT_ITEMS');
        $this->putJson('/api/v1/billing/admin/editions', ['items' => [['code' => 'BASIC', 'market_gift_items' => [['product_code' => 'crm-lite', 'qty' => 1, 'junk' => 'x']]]]], $this->admin())
            ->assertOk();
        $basic = collect($this->getJson('/api/v1/billing/admin/editions', $this->admin())->json('data.items'))->firstWhere('code', 'BASIC');
        $this->assertCount(1, $basic['market_gift_items']);
        // MySQL 的 JSON 列会重排键，按键比
        $this->assertEqualsCanonicalizing(['product_code' => 'crm-lite', 'qty' => 1], $basic['market_gift_items'][0]);
        $this->assertArrayNotHasKey('junk', $basic['market_gift_items'][0]);

        config(['billing.market.service_url' => 'http://market.test', 'billing.market.callback_token' => 'mi']);
        Http::fake([
            'market.test/api/v1/internal/market/edition-gifts/deductions*' => Http::response(['code' => 'OK', 'data' => ['deduct_cents' => 9900]]),
            'market.test/*' => Http::response(['code' => 'OK']),
        ]);
        $no = $this->buyBasic(5);
        Http::assertSent(fn ($req) => $req->url() === 'http://market.test/api/v1/internal/market/edition-gifts' && $req->hasHeader('X-Market-Internal-Token', 'mi')
            && $req['source_ref'] === 'edition:'.$no && $req['items'][0]['product_code'] === 'crm-lite' && $req['company_id'] === 5);
        $this->assertSame('DONE', DB::table('market_outbox')->where('event_key', 'edition-gift:'.$no)->value('status'));
        $this->assertSame('crm-lite', json_decode((string) DB::table('orders')->where('order_no', $no)->value('breakdown'), true)['market_gifts'][0]['product_code']);

        $this->fund(5, 50000); // 退款先冻结现金余额（老规则）
        // 退款：赠品已装 9900 → 可退 39900 − 9900；market 不可用 503
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 30001, 'reason' => '退订', 'order_no' => $no], $this->admin(900))
            ->assertStatus(409)->assertJsonPath('code', 'REFUND_EXCEEDS_PAID')->assertJsonPath('data.gift_deduct_cents', 9900);
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 30000, 'reason' => '退订', 'order_no' => $no], $this->admin(900))
            ->assertOk()->assertJsonPath('data.gift_deduct_cents', 9900);
    }

    public function test_refund_fails_closed_when_market_unavailable_and_no_gift_orders_unchanged(): void
    {
        DB::table('editions')->where('code', 'BASIC')->update(['market_gift_items' => json_encode([['product_code' => 'crm-lite', 'qty' => 1]])]);
        app(\App\Billing\Catalog::class)->flush();
        $no = $this->buyBasic(5);
        $this->assertDatabaseHas('market_outbox', ['event_key' => 'edition-gift:'.$no, 'status' => 'PENDING']); // 没配地址：只排队
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 100, 'reason' => '退订', 'order_no' => $no], $this->admin(900))
            ->assertStatus(503)->assertJsonPath('code', 'UPSTREAM_UNAVAILABLE');

        DB::table('editions')->where('code', 'BASIC')->update(['market_gift_items' => null]);
        app(\App\Billing\Catalog::class)->flush();
        $no2 = $this->buyBasic(6);
        $this->assertSame(0, DB::table('market_outbox')->where('ref_no', $no2)->count());
        Http::fake();
        $this->fund(6, 39900);
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 6, 'amount_cents' => 39900, 'reason' => '退订', 'order_no' => $no2], $this->admin(900))
            ->assertOk()->assertJsonPath('data.gift_deduct_cents', 0);
        Http::assertNothingSent();
    }
}
