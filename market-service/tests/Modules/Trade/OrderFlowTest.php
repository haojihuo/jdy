<?php

namespace Tests\Modules\Trade;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 下单 → billing → 回调反查 → 授权；服务端定价、财务权限、跨企业、幂等、回调校验 */
class OrderFlowTest extends TestCase
{
    use BillingFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
    }

    public function test_full_purchase_flow_with_server_price(): void
    {
        [$pid, $sid] = $this->makeProduct([], ['list_price_cents' => 12345]);
        // 前端塞的价格字段一律忽略
        $q = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid, 'qty' => 1, 'pay_cents' => 1, 'list_price_cents' => 1]], 'pay_cents' => 1], $this->gw(5))
            ->assertOk()->json('data');
        $this->assertSame(12345, $q['totals']['pay_cents']);
        $res = $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw(5))->assertOk()->json('data');
        $no = $res['order_no'];
        $this->assertStringStartsWith('MO', $no);
        $this->assertSame('PENDING_PAY', $res['status']);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/billing/market/orders') && $r['amount_cents'] === 12345 && $r['ref_type'] === 'MARKET_ORDER'
            && $r['lines'][0]['settle_mode'] === 'RESALE' && $r['lines'][0]['seller_type'] === 'PLATFORM' && $r['lines'][0]['invoice_issuer_type'] === 'PLATFORM' && $r['lines'][0]['owner_type'] === 'PLATFORM');
        // 同一个 submit_token 再提交：返回同一单（幂等）
        $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw(5))->assertOk()->assertJsonPath('data.order_no', $no)->assertJsonPath('data.duplicate', true);
        // 回调只当通知：billing 未付时不发授权
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'ref_id' => $no, 'status' => 'PAID'])->assertOk();
        $this->assertSame(0, DB::table('lic_licenses')->count());
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'ref_id' => $no, 'status' => 'PAID'])->assertOk();
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'ref_id' => $no, 'status' => 'PAID'])->assertOk(); // 重复回调幂等
        $this->assertSame(1, DB::table('lic_licenses')->where('company_id', 5)->where('product_id', $pid)->count());
        $line = DB::table('mkt_order_lines')->where('order_no', $no)->first();
        $this->assertSame('TO_INSTALL', $line->status);
        $this->assertSame('PERPETUAL', DB::table('lic_licenses')->where('id', $line->license_id)->value('type'));
        // 已拥有不能再买
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid]]], $this->gw(5))->assertStatus(409)->assertJsonPath('code', 'ALREADY_OWNED');
        // 跨企业看不到
        $this->getJson("/api/v1/market/orders/{$no}", $this->gw(6))->assertStatus(404);
        $this->getJson("/api/v1/market/licenses/{$line->license_id}", $this->gw(6))->assertStatus(404);
        $this->getJson("/api/v1/market/orders/{$no}", $this->gw(5))->assertOk()->assertJsonPath('data.status', 'FULFILLING');
    }

    public function test_billing_mismatch_is_blocked(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 5000]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->billingPaid($no, 1); // 金额被改
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'ref_id' => $no, 'status' => 'PAID'])->assertStatus(409)->assertJsonPath('code', 'BILLING_MISMATCH');
        $this->assertSame(0, DB::table('lic_licenses')->count());
    }

    public function test_member_cannot_order_but_can_request(): void
    {
        [, $sid] = $this->makeProduct();
        $q = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid]]], $this->gw(5, 11, 'member'))->assertOk()->json('data');
        $this->assertNull($q['submit_token']);
        $this->postJson('/api/v1/market/orders', ['submit_token' => 'x'], $this->gw(5, 11, 'member'))->assertStatus(403)->assertJsonPath('code', 'STAFF_FORBIDDEN');
        // 管理员但不是 billing 财务管理员 → 也不行
        $this->postJson('/api/v1/market/orders', ['submit_token' => 'x'], $this->gw(5, 12, 'admin'))->assertStatus(403);
        $pr = $this->postJson('/api/v1/market/purchase-requests', ['items' => [['sku_id' => $sid]], 'purpose' => '要用'], $this->gw(5, 11, 'member'))->assertOk()->json('data');
        $this->postJson("/api/v1/market/purchase-requests/{$pr['id']}/reject", ['note' => 'x'], $this->gw(5, 11, 'member'))->assertStatus(403);
        $this->postJson("/api/v1/market/purchase-requests/{$pr['id']}/reject", ['note' => 'x'], $this->gw(6))->assertStatus(404);
        $q2 = $this->postJson("/api/v1/market/purchase-requests/{$pr['id']}/checkout", [], $this->gw(5))->assertOk()->json('data');
        $no = $this->postJson('/api/v1/market/orders', ['submit_token' => $q2['submit_token']], $this->gw(5))->json('data.order_no');
        $this->assertSame('ORDERED', DB::table('mkt_purchase_requests')->where('id', $pr['id'])->value('status'));
        $this->assertSame(11, (int) DB::table('mkt_orders')->where('order_no', $no)->value('requester_user_id'));
    }

    public function test_free_order_skips_billing_and_cancel(): void
    {
        [, $free] = $this->makeProduct([], ['pricing_mode' => 'FREE', 'license_type' => 'FREE', 'list_price_cents' => 0]);
        $no = $this->buy(5, [['sku_id' => $free]]);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/billing/market/orders'));
        $this->assertNotSame('PENDING_PAY', DB::table('mkt_orders')->where('order_no', $no)->value('status'));
        $this->assertSame(1, DB::table('lic_licenses')->where('type', 'FREE')->count());

        [, $paid] = $this->makeProduct();
        $no2 = $this->buy(5, [['sku_id' => $paid]]);
        $this->postJson("/api/v1/market/orders/{$no2}/cancel", [], $this->gw(6))->assertStatus(404);
        $this->postJson("/api/v1/market/orders/{$no2}/cancel", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->postJson("/api/v1/market/orders/{$no2}/cancel", [], $this->gw(5))->assertStatus(409);
    }

    public function test_price_change_between_quote_and_submit(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 1000]);
        $q = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid]]], $this->gw(5))->json('data');
        DB::table('mkt_skus')->where('id', $sid)->update(['list_price_cents' => 2000]);
        $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw(5))->assertStatus(409)->assertJsonPath('code', 'PRICE_CHANGED');
    }

    public function test_line_state_machine_rejects_illegal_jump(): void
    {
        [, $sid] = $this->makeProduct();
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $id = (int) DB::table('mkt_order_lines')->where('order_no', $no)->value('id');
        $this->expectException(\App\Support\MarketException::class);
        app(\App\Modules\Trade\Services\OrderLines::class)->mark($id, 'COMPLETED');
    }
}
