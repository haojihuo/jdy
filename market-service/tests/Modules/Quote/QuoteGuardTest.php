<?php

namespace Tests\Modules\Quote;

use App\Modules\Core\Services\Features;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Service\Ms2Fakes;
use Tests\TestCase;

/** C4 · 询价：撤回 / 婉拒、改价后旧报价作废、不能绕过报价下单、一份报价只能下一单、服务商看不到买家身份 */
class QuoteGuardTest extends TestCase
{
    use Ms2Fakes;

    private int $pid;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeMs2();
        Features::override(['quote' => true]);
        [$this->pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70], ['pricing_mode' => 'QUOTE', 'list_price_cents' => 0]);
        $this->seller(7);
    }

    private function ask(int $cid = 5): string
    {
        return $this->postJson('/api/v1/market/quotes', ['product_id' => $this->pid, 'requirement' => '要定制', 'contact' => '张三 内线 8001'], $this->gw($cid))->assertOk()->json('data.request_no');
    }

    private function quote(string $no, int $price, array $x = []): string
    {
        return $this->postJson("/api/v1/market/partner/quotes/$no/quote", $x + ['price_cents' => $price], $this->gw(70))->assertOk()->json('data.quote_no');
    }

    private function accept(string $no, string $q, int $cid = 5)
    {
        return $this->postJson("/api/v1/market/quotes/$no/accept", ['quote_no' => $q], $this->gw($cid));
    }

    /** 标成「询价」的公开规格（标价可能是 0）不能直接下单、加清单、提采购申请 */
    public function test_public_quote_sku_cannot_be_bought_directly(): void
    {
        Features::override(['cart' => true]);
        $sku = (int) DB::table('mkt_skus')->where('product_id', $this->pid)->value('id');
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sku]]], $this->gw(5))->assertStatus(409)->assertJsonPath('data.state', 'QUOTE_REQUIRED');
        $this->postJson('/api/v1/market/cart/items', ['sku_id' => $sku], $this->gw(5))->assertStatus(409);
        $this->postJson('/api/v1/market/purchase-requests', ['items' => [['sku_id' => $sku, 'qty' => 1]]], $this->gw(5))->assertStatus(409);
    }

    public function test_seller_withdraws_then_buyer_cannot_accept(): void
    {
        $no = $this->ask();
        $q = $this->quote($no, 5000);
        $this->seller(8);
        $this->postJson("/api/v1/market/partner/quotes/$no/withdraw", ['quote_no' => $q], $this->gw(80))->assertStatus(404);
        $this->seller(7);
        $this->postJson("/api/v1/market/partner/quotes/$no/withdraw", ['quote_no' => $q], $this->gw(70))->assertOk()->assertJsonPath('data.status', 'OPEN');
        $this->accept($no, $q)->assertStatus(409);
        $this->assertSame(0, DB::table('mkt_skus')->whereNotNull('private_company_id')->count());
        // 接受之后不能再撤回
        $q2 = $this->quote($no, 6000);
        $this->accept($no, $q2)->assertOk();
        $this->postJson("/api/v1/market/partner/quotes/$no/withdraw", ['quote_no' => $q2], $this->gw(70))->assertStatus(409);
    }

    public function test_repriced_old_quote_is_dead(): void
    {
        $no = $this->ask();
        $old = $this->quote($no, 5000);
        $new = $this->quote($no, 9000);
        $this->accept($no, $old)->assertStatus(409);
        $sku = $this->accept($no, $new)->assertOk()->json('data.sku_id');
        $this->assertSame(9000, (int) DB::table('mkt_skus')->where('id', $sku)->value('list_price_cents'));
        // 接受后服务商不能再改价
        $this->postJson("/api/v1/market/partner/quotes/$no/quote", ['price_cents' => 1], $this->gw(70))->assertStatus(409);
    }

    public function test_seller_declines_with_reason(): void
    {
        $no = $this->ask();
        $this->postJson("/api/v1/market/partner/quotes/$no/decline", [], $this->gw(70))->assertStatus(422);
        $this->postJson("/api/v1/market/partner/quotes/$no/decline", ['reason' => '档期已满'], $this->gw(70))->assertOk()->assertJsonPath('data.status', 'DECLINED');
        $this->getJson("/api/v1/market/quotes/$no", $this->gw(5))->assertOk()->assertJsonPath('data.close_reason', '档期已满');
        $this->ask(); // 婉拒后可以重新询价
    }

    /** 一份报价只能成交一次：下单后（待付款 / 已付款）不能再用；没付款关单后可以再用；过期后不行 */
    public function test_quote_is_single_use(): void
    {
        $this->serviceProduct();
        $this->pid = (int) DB::table('mkt_products')->where('product_type', 'SERVICE')->value('id');
        Features::override(['quote' => true]);
        $no = $this->ask();
        $sku = $this->accept($no, $this->quote($no, 5000, ['qty' => 5]))->assertOk()->json('data.sku_id');
        $chk = fn (int $qty = 1) => $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sku, 'qty' => $qty]]], $this->gw(5));
        $chk(2)->assertStatus(422); // 报价是整单总价，不能按数量放大
        // 两张确认单抢同一份报价：只成一单
        $t1 = $chk()->assertOk()->json('data.submit_token');
        $t2 = $chk()->assertOk()->json('data.submit_token');
        $order = $this->postJson('/api/v1/market/orders', ['submit_token' => $t1], $this->gw(5))->assertOk()->json('data.order_no');
        $this->postJson('/api/v1/market/orders', ['submit_token' => $t2], $this->gw(5))->assertStatus(409);
        $chk()->assertStatus(409)->assertJsonPath('data.state', 'QUOTE_ORDERED');
        // 取消 → 可以再下
        $this->postJson("/api/v1/market/orders/$order/cancel", [], $this->gw(5))->assertOk();
        $order2 = $this->buy(5, [['sku_id' => $sku]]);
        $this->pay($order2);
        $this->assertSame('ORDERED', DB::table('mkq_requests')->where('request_no', $no)->value('status'));
        $chk()->assertStatus(409);
        $this->getJson("/api/v1/market/quotes/$no", $this->gw(5))->assertOk()->assertJsonPath('data.order_no', $order2);
    }

    public function test_accepted_quote_expires(): void
    {
        $no = $this->ask();
        $sku = $this->accept($no, $this->quote($no, 5000, ['valid_days' => 1]))->assertOk()->json('data.sku_id');
        $this->travel(2)->days();
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sku]]], $this->gw(5))->assertStatus(404);
        $this->artisan('market:quote-sweep')->assertExitCode(0);
        $this->assertSame('EXPIRED', DB::table('mkq_requests')->where('request_no', $no)->value('status'));
        $this->travelBack();
        $this->postJson('/api/v1/market/quotes', ['product_id' => $this->pid, 'requirement' => '再来'], $this->gw(5))->assertOk();
    }

    /** 接受前服务商看不到企业号、联系人、经办人；接受后能看到企业号和联系人 */
    public function test_partner_cannot_see_buyer_before_accept(): void
    {
        $no = $this->ask();
        foreach (["/api/v1/market/partner/quotes/$no" => 'data', '/api/v1/market/partner/quotes' => 'data.items.0'] as $url => $path) {
            $d = $this->getJson($url, $this->gw(70))->assertOk()->json($path);
            $this->assertArrayNotHasKey('company_id', $d, $url);
            $this->assertArrayNotHasKey('user_id', $d, $url);
            $this->assertArrayNotHasKey('contact', $d, $url);
        }
        $this->accept($no, $this->quote($no, 5000))->assertOk();
        $d = $this->getJson("/api/v1/market/partner/quotes/$no", $this->gw(70))->assertOk()->json('data');
        $this->assertSame(5, $d['company_id']);
        $this->assertSame('张三 内线 8001', $d['contact']);
    }

    public function test_milestones_must_sum_to_100(): void
    {
        $no = $this->ask();
        $this->postJson("/api/v1/market/partner/quotes/$no/quote", ['price_cents' => 100, 'milestones' => [['name' => 'a', 'pct' => 40], ['name' => 'b', 'pct' => 40]]], $this->gw(70))->assertStatus(422);
    }

    /** 专属报价已经谈好价：不再叠加券和满减 */
    public function test_no_coupon_on_quoted_price(): void
    {
        Features::override(['coupon' => true, 'quote' => true]);
        $c = (int) DB::table('mkc_campaigns')->insertGetId(['code' => 'C1', 'kind' => 'COUPON', 'name' => '券', 'status' => 'ACTIVE', 'rules' => json_encode(['type' => 'AMOUNT', 'value' => 100]), 'created_at' => now(), 'updated_at' => now()]);
        $cp = $this->postJson("/api/v1/market/coupons/campaigns/{$c}/claim", [], $this->gw(5))->assertOk()->json('data.coupon_no');
        $no = $this->ask();
        $sku = $this->accept($no, $this->quote($no, 5000))->assertOk()->json('data.sku_id');
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sku]], 'coupon_nos' => [$cp]], $this->gw(5))->assertStatus(422);
    }

    /** 平台能关掉异常需求单（写原因），关掉后不能接受 */
    public function test_admin_closes_request(): void
    {
        $no = $this->ask();
        $q = $this->quote($no, 5000);
        $this->postJson("/api/v1/market/admin/quotes/$no/close", ['reason' => '疑似飞单'], $this->gw(5))->assertStatus(403);
        $this->postJson("/api/v1/market/admin/quotes/$no/close", ['reason' => '疑似飞单'], $this->admin())->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->accept($no, $q)->assertStatus(409);
    }

    /** 关单被 billing 拒绝：报价继续归那张单，不能再下第二单，过了有效期也不作废；之后付款照常成交 */
    public function test_quote_stays_held_when_close_is_refused(): void
    {
        $no = $this->ask();
        $sku = $this->accept($no, $this->quote($no, 5000, ['valid_days' => 1]))->assertOk()->json('data.sku_id');
        $order = $this->buy(5, [['sku_id' => $sku]]);
        $this->closeRefused = ['*'];
        $this->postJson("/api/v1/market/orders/{$order}/cancel", [], $this->gw(5))->assertStatus(409);
        $this->assertSame($order, DB::table('mkq_quotes')->where('private_sku_id', $sku)->value('order_no'));
        $r = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sku]]], $this->gw(5))->assertStatus(409)->assertJsonPath('data.state', 'QUOTE_ORDERED');
        // R18 / RT3：冲突时不带报价号、订单号
        $this->assertStringNotContainsString($order, (string) $r->getContent());
        $this->assertStringNotContainsString((string) DB::table('mkq_quotes')->where('private_sku_id', $sku)->value('quote_no'), (string) $r->getContent());
        $this->travel(2)->days();
        $this->artisan('market:quote-sweep')->assertExitCode(0);
        $this->assertSame('ACCEPTED', DB::table('mkq_quotes')->where('private_sku_id', $sku)->value('status'));
        $this->pay($order);
        $this->assertSame('ORDERED', DB::table('mkq_requests')->where('request_no', $no)->value('status'));
        $this->travelBack();
    }

    /**
     * R18 / RT3：报价数据指向公开规格（靶场预置数据就是这样）时，公开规格照常能买，也不会被占用或标成已下单；
     * 专属报价被占用时，冲突提示里没有别家的报价号、订单号
     */
    public function test_quote_pointing_at_public_sku_does_not_lock_it(): void
    {
        [$pid, $pub] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $no = $this->ask();
        $qno = $this->quote($no, 5000);
        DB::table('mkq_quotes')->where('quote_no', $qno)->update(['status' => 'ACCEPTED', 'private_sku_id' => $pub, 'order_no' => null]);
        $o6 = $this->buy(6, [['sku_id' => $pub]]);
        $this->assertNull(DB::table('mkq_quotes')->where('quote_no', $qno)->value('order_no'));
        $this->pay($o6);
        $this->assertSame('ACCEPTED', DB::table('mkq_quotes')->where('quote_no', $qno)->value('status'));
        $this->buy(9, [['sku_id' => $pub]]);
        // 旧数据里已经挂着别家订单号的报价，也不会再挡公开规格
        DB::table('mkq_quotes')->where('quote_no', $qno)->update(['order_no' => 'MO-OTHER-COMPANY']);
        $r = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $pub]]], $this->gw(8))->assertOk();
        $this->assertStringNotContainsString('MO-OTHER-COMPANY', (string) $r->getContent());
        $this->assertStringNotContainsString($qno, (string) $r->getContent());
    }

    /** 询价没有绕过「不能买自己商品」的入口：询价后商品才归到本企业，接受了也下不了单 */
    public function test_quote_cannot_bypass_own_product_rule(): void
    {
        $this->postJson('/api/v1/market/quotes', ['product_id' => $this->pid, 'requirement' => 'x'], $this->gw(70))->assertStatus(422);
        $no = $this->ask();
        $sku = $this->accept($no, $this->quote($no, 5000))->assertOk()->json('data.sku_id');
        DB::table('mkt_products')->where('id', $this->pid)->update(['owner_company_id' => 5]);
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sku]]], $this->gw(5))->assertStatus(409)->assertJsonPath('data.state', 'OWN_PRODUCT');
        $this->assertSame(0, DB::table('mkt_orders')->count());
    }
}
