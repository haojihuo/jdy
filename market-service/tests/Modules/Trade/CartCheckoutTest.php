<?php

namespace Tests\Modules\Trade;

use App\Modules\Core\Services\Features;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** C4 · 购物车：一件有问题不拖累其他件、逐件给原因和价格、不能加别人的专属规格 */
class CartCheckoutTest extends TestCase
{
    use BillingFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
        Features::override(['cart' => true]);
    }

    private function add(int $cid, int $sku, int $qty = 1)
    {
        return $this->postJson('/api/v1/market/cart/items', ['sku_id' => $sku, 'qty' => $qty], $this->gw($cid));
    }

    public function test_one_bad_item_does_not_block_the_rest(): void
    {
        [, $ok1] = $this->makeProduct(['title' => '好的一'], ['list_price_cents' => 1000]);
        [$pOff, $off] = $this->makeProduct(['title' => '下架的'], ['list_price_cents' => 2000]);
        [$pOwn, $own] = $this->makeProduct(['title' => '已有的'], ['list_price_cents' => 3000]);
        [, $ok2] = $this->makeProduct(['title' => '好的二'], ['list_price_cents' => 4000]);
        foreach ([$ok1, $off, $own, $ok2] as $s) {
            $this->add(5, $s)->assertOk();
        }
        DB::table('mkt_products')->where('id', $pOff)->update(['status' => 'OFF_SHELF']);
        app(\App\Modules\License\Services\Licenses::class)->grant(['company_id' => 5, 'product_id' => $pOwn, 'type' => 'PERPETUAL', 'mode' => 'COPY', 'source' => 'ADMIN', 'source_ref' => 'x']);
        $items = collect($this->getJson('/api/v1/market/cart', $this->gw(5))->assertOk()->json('data.items'))->keyBy('title');
        $this->assertTrue($items['好的一']['buyable']);
        $this->assertSame(1000, $items['好的一']['pay_cents']);
        $this->assertFalse($items['下架的']['buyable']);
        $this->assertFalse($items['已有的']['buyable']);
        $this->assertStringContainsString('已拥有', $items['已有的']['reason']);
        $q = $this->postJson('/api/v1/market/cart/checkout', [], $this->gw(5))->assertOk()->json('data');
        $this->assertSame(5000, $q['totals']['pay_cents']);
        $this->assertCount(2, $q['lines']);
        $this->assertEqualsCanonicalizing(['下架的', '已有的'], array_column($q['skipped'], 'title'));
        // 下单、付款后：买到的从清单里消失，没买成的还在
        $no = $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw(5))->assertOk()->json('data.order_no');
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'status' => 'PAID', 'event_key' => 'k'])->assertOk();
        $this->assertEqualsCanonicalizing([$off, $own], DB::table('mkt_cart_items')->pluck('sku_id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_all_bad_gives_clear_error(): void
    {
        [$p, $s] = $this->makeProduct();
        $this->add(5, $s)->assertOk();
        DB::table('mkt_products')->where('id', $p)->update(['status' => 'OFF_SHELF']);
        $this->postJson('/api/v1/market/cart/checkout', [], $this->gw(5))->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
    }

    /** 同一商品两个规格：只算一个，另一个说明原因 */
    public function test_two_skus_of_one_product(): void
    {
        [$p, $s1] = $this->makeProduct([], ['list_price_cents' => 1000]);
        $s2 = (int) DB::table('mkt_skus')->insertGetId(['product_id' => $p, 'sku_code' => 'x2', 'name' => '高级版', 'pricing_mode' => 'ONE_TIME', 'license_type' => 'PERPETUAL', 'install_mode' => 'COPY',
            'list_price_cents' => 2000, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $this->add(5, $s1)->assertOk();
        $this->add(5, $s2)->assertOk();
        $q = $this->postJson('/api/v1/market/cart/checkout', [], $this->gw(5))->assertOk()->json('data');
        $this->assertCount(1, $q['lines']);
        $this->assertCount(1, $q['skipped']);
    }

    /** 别的企业的专属规格、停用的规格、没开放的商品类型都加不进来（也不泄露名称） */
    public function test_cannot_add_unsellable_sku(): void
    {
        [$p, $s] = $this->makeProduct();
        $priv = (int) DB::table('mkt_skus')->insertGetId(['product_id' => $p, 'sku_code' => 'priv', 'name' => '专属', 'pricing_mode' => 'QUOTE', 'license_type' => 'PERPETUAL', 'install_mode' => 'COPY',
            'list_price_cents' => 1, 'private_company_id' => 6, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $this->add(5, $priv)->assertStatus(404);
        DB::table('mkt_skus')->where('id', $s)->update(['status' => 'INACTIVE']);
        $this->add(5, $s)->assertStatus(404);
        $svc = $this->makeProduct(['product_type' => 'SERVICE'])[1];
        $this->add(5, $svc)->assertStatus(403);
        $this->assertSame(0, DB::table('mkt_cart_items')->count());
    }

    /** 清单按人分开，互相看不到；别人的清单项改不了删不了 */
    public function test_cart_is_per_user(): void
    {
        [, $s] = $this->makeProduct();
        $id = $this->add(5, $s)->assertOk()->json('data.items.0.id');
        $this->getJson('/api/v1/market/cart', $this->gw(5, 11))->assertOk()->assertJsonCount(0, 'data.items');
        $this->putJson("/api/v1/market/cart/items/{$id}", ['qty' => 2], $this->gw(6))->assertStatus(404);
        $this->deleteJson("/api/v1/market/cart/items/{$id}", [], $this->gw(6))->assertOk();
        $this->assertSame(1, DB::table('mkt_cart_items')->count());
    }
}
