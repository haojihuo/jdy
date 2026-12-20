<?php

namespace Tests\Modules\Quote;

use App\Modules\Core\Services\Features;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Service\Ms2Fakes;
use Tests\TestCase;

/** MS2 · Quote：需求单 → 伙伴报价 → 财务接受 → 专属 SKU（只对本企业、价格服务端定）→ 下单；开关、越权、K14 */
class QuoteTest extends TestCase
{
    use Ms2Fakes;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
        Features::override(['quote' => true]);
    }

    public function test_request_quote_accept_and_buy(): void
    {
        [$pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $this->postJson('/api/v1/market/quotes', ['product_id' => $pid, 'requirement' => '要 50 人的定制'], $this->gw(5, 11, 'member'))->assertStatus(403);
        $no = $this->postJson('/api/v1/market/quotes', ['product_id' => $pid, 'requirement' => '要 50 人的定制', 'qty' => 1], $this->gw(5))->assertOk()->json('data.request_no');
        $this->postJson('/api/v1/market/quotes', ['product_id' => $pid, 'requirement' => '再来'], $this->gw(5))->assertStatus(409);
        // 别的伙伴看不到；商品主人报价
        $this->seller(8);
        $this->postJson("/api/v1/market/partner/quotes/$no/quote", ['price_cents' => 1], $this->gw(80))->assertStatus(404);
        $this->seller(7);
        $this->postJson("/api/v1/market/partner/quotes/$no/quote", ['price_cents' => 8888, 'valid_days' => 31], $this->gw(70))->assertStatus(422);
        $qno = $this->postJson("/api/v1/market/partner/quotes/$no/quote", ['price_cents' => 8888, 'valid_days' => 7, 'note' => '含实施'], $this->gw(70))->assertOk()->json('data.quote_no');
        // 别的企业不能接受；成员不能接受
        $this->postJson("/api/v1/market/quotes/$no/accept", ['quote_no' => $qno], $this->gw(6))->assertStatus(404);
        $this->postJson("/api/v1/market/quotes/$no/accept", ['quote_no' => $qno], $this->gw(5, 11, 'member'))->assertStatus(403);
        $sku = $this->postJson("/api/v1/market/quotes/$no/accept", ['quote_no' => $qno], $this->gw(5))->assertOk()->json('data.sku_id');
        // 重复接受：幂等返回同一个 SKU
        $this->assertSame($sku, $this->postJson("/api/v1/market/quotes/$no/accept", ['quote_no' => $qno], $this->gw(5))->assertOk()->json('data.sku_id'));
        $this->assertSame(5, (int) DB::table('mkt_skus')->where('id', $sku)->value('private_company_id'));
        // 价格以专属 SKU 为准；别的企业用这个 SKU 下不了单
        $order = $this->buy(5, [['sku_id' => $sku]]);
        $this->assertSame(8888, (int) DB::table('mkt_orders')->where('order_no', $order)->value('pay_cents'));
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sku]]], $this->gw(6))->assertStatus(404);
    }

    public function test_switch_off_and_k14(): void
    {
        [$pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        Features::override(['quote' => false]);
        $this->postJson('/api/v1/market/quotes', ['product_id' => $pid, 'requirement' => 'x'], $this->gw(5))->assertStatus(403)->assertJsonPath('data.feature', 'quote');
        $this->getJson('/api/v1/market/quotes', $this->gw(5))->assertOk();
        Features::override(['quote' => true]);
        $this->serviceProduct();
        $svc = (int) DB::table('mkt_products')->where('product_type', 'SERVICE')->value('id');
        Features::override(['service_standalone' => false]);
        $this->postJson('/api/v1/market/quotes', ['product_id' => $svc, 'requirement' => 'x'], $this->gw(5))->assertJsonPath('code', 'SERVICE_STANDALONE_DISABLED');
    }

    public function test_expiry_sweep(): void
    {
        [$pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $no = $this->postJson('/api/v1/market/quotes', ['product_id' => $pid, 'requirement' => 'x'], $this->gw(5))->assertOk()->json('data.request_no');
        $this->seller(7);
        $qno = $this->postJson("/api/v1/market/partner/quotes/$no/quote", ['price_cents' => 500, 'valid_days' => 1], $this->gw(70))->assertOk()->json('data.quote_no');
        $this->travel(2)->days();
        $this->artisan('market:quote-sweep')->assertExitCode(0);
        $this->postJson("/api/v1/market/quotes/$no/accept", ['quote_no' => $qno], $this->gw(5))->assertStatus(409);
        $this->travelBack();
    }
}
