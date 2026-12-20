<?php

namespace Tests\Modules\Trade;

use App\Modules\Core\Services\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** 服务商企业（70）不能买自己上架的商品：直接下单、购物车、组合、报价单、采购申请、续费、旧确认单、委托（M1 §9） */
class OwnProductTest extends TestCase
{
    use BillingFake;

    private int $pid;

    private int $sku;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
        Features::override(['cart' => true, 'quote' => true, 'subscription' => true]);
        [$this->pid, $this->sku] = $this->makeProduct(['title' => '自家应用', 'owner_partner_id' => 7, 'owner_company_id' => 70], ['list_price_cents' => 5000]);
    }

    private function checkout(int $cid, array $items): TestResponse
    {
        return $this->postJson('/api/v1/market/checkout', ['items' => $items], $this->gw($cid));
    }

    private function refused(TestResponse $r): void
    {
        $r->assertStatus(409)->assertJsonPath('data.state', 'OWN_PRODUCT');
        $this->assertStringContainsString('本企业自己上架的商品，不能购买', $r->json('message'));
    }

    public function test_direct_cart_and_purchase_request_are_refused(): void
    {
        $this->refused($this->checkout(70, [['sku_id' => $this->sku]]));
        $this->refused($this->postJson('/api/v1/market/cart/items', ['sku_id' => $this->sku], $this->gw(70)));
        $this->refused($this->postJson('/api/v1/market/purchase-requests', ['items' => [['sku_id' => $this->sku, 'qty' => 1]]], $this->gw(70)));
        $this->checkout(5, [['sku_id' => $this->sku]])->assertOk();
    }

    /** 以前就放在清单里的：标明原因，其他件照常结算 */
    public function test_item_already_in_cart_is_skipped_with_reason(): void
    {
        [$p2, $s2] = $this->makeProduct([], ['list_price_cents' => 1000]);
        $this->postJson('/api/v1/market/cart/items', ['sku_id' => $s2], $this->gw(70))->assertOk();
        DB::table('mkt_cart_items')->insert(['cart_id' => DB::table('mkt_carts')->where('company_id', 70)->value('id'), 'product_id' => $this->pid, 'sku_id' => $this->sku, 'qty' => 1, 'selected' => true,
            'created_at' => now(), 'updated_at' => now()]);
        $q = $this->postJson('/api/v1/market/cart/checkout', [], $this->gw(70))->assertOk()->json('data');
        $this->assertSame([$p2], array_column($q['lines'], 'product_id'));
        $this->assertStringContainsString('不能购买', $q['skipped'][0]['reason']);
    }

    /** 别人的组合里带了自己的商品也不行 */
    public function test_bundle_containing_own_product_is_refused(): void
    {
        [$b, $sb] = $this->makeProduct([], ['list_price_cents' => 1000]);
        [$bid, $bsku] = $this->makeProduct(['title' => '组合包', 'product_type' => 'BUNDLE', 'bundle_kind' => 'SAME_OWNER'], ['list_price_cents' => 5500], false);
        foreach ([[$this->pid, $this->sku], [$b, $sb]] as $i => [$p, $s]) {
            DB::table('mkt_bundle_items')->insert(['bundle_product_id' => $bid, 'child_product_id' => $p, 'child_sku_id' => $s, 'sort' => $i, 'created_at' => now(), 'updated_at' => now()]);
        }
        $r = $this->checkout(70, [['sku_id' => $bsku]]);
        $this->refused($r);
        $this->assertStringContainsString('组合包', $r->json('message'));
        $this->checkout(5, [['sku_id' => $bsku]])->assertOk();
    }

    /** 报价单生成的专属规格、对自己商品的询价 */
    public function test_private_quote_sku_is_refused(): void
    {
        $priv = (int) DB::table('mkt_skus')->insertGetId(['product_id' => $this->pid, 'sku_code' => 'own-priv', 'name' => '专属', 'pricing_mode' => 'QUOTE', 'license_type' => 'PERPETUAL', 'install_mode' => 'COPY',
            'list_price_cents' => 1, 'private_company_id' => 70, 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $this->refused($this->checkout(70, [['sku_id' => $priv]]));
        $this->postJson('/api/v1/market/quotes', ['product_id' => $this->pid, 'requirement' => 'x'], $this->gw(70))->assertStatus(422);
    }

    /** 拿到确认单之后商品才归到本企业名下：提交时仍然拦住，不生成订单 */
    public function test_old_token_is_refused_on_submit(): void
    {
        DB::table('mkt_products')->where('id', $this->pid)->update(['owner_company_id' => 71]);
        $token = $this->checkout(70, [['sku_id' => $this->sku]])->assertOk()->json('data.submit_token');
        DB::table('mkt_products')->where('id', $this->pid)->update(['owner_company_id' => 70]);
        $this->refused($this->postJson('/api/v1/market/orders', ['submit_token' => $token], $this->gw(70)));
        $this->assertSame(0, DB::table('mkt_orders')->count());
    }

    public function test_renewal_of_own_product_is_refused(): void
    {
        [$p] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70], ['pricing_mode' => 'SUBSCRIPTION', 'license_type' => 'SUBSCRIPTION', 'period_months' => 12, 'list_price_cents' => 900]);
        $lid = app(\App\Modules\License\Services\Licenses::class)->grant(['company_id' => 70, 'product_id' => $p, 'sku_id' => (int) DB::table('mkt_skus')->where('product_id', $p)->value('id'),
            'type' => 'SUBSCRIPTION', 'mode' => 'COPY', 'source' => 'ADMIN', 'source_ref' => 'own-sub', 'expires_at' => now()->addMonth()->format('Y-m-d H:i:s')]);
        $this->expectExceptionMessage('不能购买');
        app(\App\Modules\License\Services\Renewals::class)->renew(DB::table('lic_licenses')->where('id', $lid)->first(), 10);
    }

    /** 服务商以委托身份进客户企业：一律不能下单（原有规则，防回退） */
    public function test_delegate_session_cannot_order_for_client(): void
    {
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $this->sku]]], $this->gw(5, 10, 'super_admin', false, 99))->assertStatus(403)->assertJsonPath('code', 'DELEGATE_FORBIDDEN');
    }

    /** 平台企业买平台自营：不受影响 */
    public function test_platform_products_are_not_affected(): void
    {
        [, $s] = $this->makeProduct([], ['list_price_cents' => 100]);
        $this->checkout(1, [['sku_id' => $s]])->assertOk();
        $this->checkout(70, [['sku_id' => $s]])->assertOk();
    }
}
