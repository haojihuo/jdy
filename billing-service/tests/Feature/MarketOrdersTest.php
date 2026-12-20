<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 应用市场订单（product/15 MH1 / MH2 / MH4 / MH5 / MH9 / MH10 / MH11）：
 * 专用口令、建单幂等与校验、余额 / 预存款付款、行分摊、回调 market、对公转账自动付款、超时关单、自动续费、组合预检、撮合开关。
 */
class MarketOrdersTest extends TestCase
{
    use MarketHelpers;

    public function test_market_routes_only_accept_market_token(): void
    {
        $body = ['company_id' => 5, 'market_order_no' => 'M1', 'amount_cents' => 100, 'lines' => [['alloc_cents' => 100]]];
        $this->postJson('/api/v1/internal/billing/market/orders', $body)->assertStatus(403);
        // 公共口令（哪怕自报 market-service）、伙伴口令都进不去
        $this->postJson('/api/v1/internal/billing/market/orders', $body, ['X-Billing-Internal-Token' => 'test-internal-token', 'X-Service-Name' => 'market-service'])
            ->assertStatus(403)->assertJsonPath('code', 'BILLING_FORBIDDEN');
        $this->postJson('/api/v1/internal/billing/market/orders', $body, $this->internal(0, 'partner-service'))->assertStatus(403);
        $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => [['settle_due_at' => now()->toIso8601String()]]], $this->internal(0, 'ai-service'))->assertStatus(403);
        // 市场口令不能调伙伴资金接口
        $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 5], $this->mh())->assertStatus(403);
        // 平台端：非平台管理员 403
        $this->getJson('/api/v1/billing/admin/market-refunds', $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/billing/admin/settlements', $this->gw(5))->assertStatus(403);
        // 企业端转账付款要财务权限
        $this->postJson('/api/v1/billing/orders/X/transfer', [], $this->gw(5, 10, 'member'))->assertStatus(403);
        // receivable-summary：market、partner 可以，其他服务不行
        $this->getJson('/api/v1/internal/billing/partners/501/receivable-summary', $this->mh())->assertOk()->assertJsonPath('data.unsettled_cents', 0);
        $this->getJson('/api/v1/internal/billing/partners/501/receivable-summary', $this->internal(0, 'partner-service'))->assertOk();
        $this->getJson('/api/v1/internal/billing/partners/501/receivable-summary', $this->internal(0))->assertStatus(403);
    }

    public function test_create_validation_and_idempotency(): void
    {
        $r = $this->marketOrder(5, 'MO-1')->assertOk()->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.duplicate', false)
            ->assertJsonPath('data.category', 'MARKET')->assertJsonPath('data.payable_cents', 10000);
        $no = $r->json('data.order_no');
        $this->assertCount(2, $r->json('data.market_lines'));
        $this->assertSame(7000, (int) $this->line($no, 2)->settle_basis_cents);
        $this->assertSame(0, (int) $this->line($no, 1)->settle_basis_cents);
        // 同一市场单号重放：同一张
        $this->marketOrder(5, 'MO-1')->assertOk()->assertJsonPath('data.order_no', $no)->assertJsonPath('data.duplicate', true);
        $this->marketOrder(5, 'MO-1', 9999, [['alloc_cents' => 9999]])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        // 按市场单号也能查
        $this->getJson('/api/v1/internal/billing/market/orders/MO-1', $this->mh())->assertOk()->assertJsonPath('data.order_no', $no);
        $this->getJson('/api/v1/internal/billing/market/orders/NOPE', $this->mh())->assertStatus(404);

        $this->marketOrder(5, 'MO-2', 100, [['alloc_cents' => 60]])->assertStatus(422)->assertJsonPath('code', 'LINES_MISMATCH');
        $this->marketOrder(5, 'MO-3', 0, [['alloc_cents' => 0]])->assertStatus(422)->assertJsonPath('code', 'ZERO_AMOUNT');
        $this->marketOrder(5, 'MO-4', 100, [['alloc_cents' => 100, 'seller_type' => 'PARTNER', 'seller_partner_id' => 501]])->assertStatus(422)->assertJsonPath('code', 'INVALID_LINES');
        $this->marketOrder(5, 'MO-5', 100, [['alloc_cents' => 50, 'line_no' => 1], ['alloc_cents' => 50, 'line_no' => 1]])->assertStatus(422);
        // 撮合开关默认关
        $this->marketOrder(5, 'MO-6', 100, [['alloc_cents' => 100, 'settle_mode' => 'MARKETPLACE', 'seller_partner_id' => 501, 'invoice_issuer_id' => 501]])
            ->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED')->assertJsonPath('data.feature', 'marketplace');
        $this->assertSame(1, DB::table('orders')->whereIn('type', ['MARKET'])->count());
    }

    public function test_pay_with_balance_allocates_lines_and_calls_back_market(): void
    {
        config(['billing.market.callback_url' => 'http://market.test/api/v1/internal/market/billing-callback', 'billing.market.callback_token' => 'mtok']);
        Http::fake(['market.test/*' => Http::response(['code' => 'OK'])]);
        $no = $this->paidMarketOrder(5, 'MO-P', 6000, 4000);
        $o = DB::table('orders')->where('order_no', $no)->first();
        $this->assertSame(4000, (int) $o->paid_gift_cents);
        $this->assertSame(6000, (int) $o->paid_cash_cents);
        // 行：现金按分摊比例拆（3000:7000 → 1800 / 4200），其余赠送金
        $this->assertSame([1800, 1200], [(int) $this->line($no, 1)->paid_cash_cents, (int) $this->line($no, 1)->paid_gift_cents]);
        $this->assertSame([4200, 2800], [(int) $this->line($no, 2)->paid_cash_cents, (int) $this->line($no, 2)->paid_gift_cents]);
        Http::assertSent(fn ($req) => $req->url() === 'http://market.test/api/v1/internal/market/billing-callback'
            && $req->hasHeader('X-Market-Internal-Token', 'mtok') && $req['status'] === 'PAID' && $req['market_order_no'] === 'MO-P' && $req['paid']['gift_cents'] === 4000);
        $this->assertSame('DONE', DB::table('market_outbox')->where('event_key', $no.':PAID')->value('status'));
        // 重复付：幂等
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'PAID');
        $this->assertSame(1, DB::table('wallet_txns')->where('biz_type', 'MARKET_PAY')->count());
        // 企业端订单列表：MARKET 分类能筛出来，PLAN 不含
        $this->getJson('/api/v1/billing/orders?category=MARKET', $this->gw(5))->assertOk()->assertJsonPath('data.items.0.order_no', $no)
            ->assertJsonPath('data.items.0.market_path', '/app-market/orders?no=MO-P');
        $this->assertSame([], array_values(array_filter($this->getJson('/api/v1/billing/orders?category=PLAN', $this->gw(5))->json('data.items'), fn ($i) => $i['order_no'] === $no)));
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
        // 余额不足 402
        $no2 = $this->marketOrder(5, 'MO-P2')->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no2}/pay", [], $this->gw(5))->assertStatus(402);
        // 别的企业付不了
        $this->postJson("/api/v1/billing/orders/{$no2}/pay", [], $this->gw(6))->assertStatus(404);
    }

    public function test_pay_from_prepaid_wallet(): void
    {
        $this->fund(6, 200000);
        $top = $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 6, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'PREPAID', 'amount_cents' => 100000, 'idempotency_key' => 'tp6'],
            $this->internal(0, 'partner-service'))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$top}/pay", [], $this->gw(6))->assertOk();
        $no = $this->marketOrder(6, 'MO-PP', 50000)->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['source' => 'TYPED:PREPAID'], $this->gw(6))->assertOk()
            ->assertJsonPath('data.paid_typed_cents', 50000)->assertJsonPath('data.paid_wallet_code', 'PREPAID');
        $this->assertSame(50000, (int) DB::table('typed_wallets')->where('company_id', 6)->where('wallet_code', 'PREPAID')->value('available_cents'));
        $this->assertSame(47000, (int) $this->line($no, 2)->paid_typed_cents);
        // 保证金不能消费
        $no2 = $this->marketOrder(6, 'MO-PP2', 100, [['alloc_cents' => 100]])->assertOk()->json('data.order_no');
        $this->assertGreaterThanOrEqual(400, $this->postJson("/api/v1/billing/orders/{$no2}/pay", ['source' => 'TYPED:DEPOSIT'], $this->gw(6))->status());
        $this->assertSame('PENDING', DB::table('orders')->where('order_no', $no2)->value('status'));
        $this->assertSame([], app(Reconciler::class)->checkCompany(6));
    }

    public function test_bank_transfer_auto_pays_order(): void
    {
        $no = $this->marketOrder(5, 'MO-T', 20000)->json('data.order_no');
        $rc = $this->postJson("/api/v1/billing/orders/{$no}/transfer", [], $this->gw(5))->assertOk()->assertJsonPath('data.amount_cents', 20000)->json('data.recharge_no');
        // 重复点：同一张充值单
        $this->postJson("/api/v1/billing/orders/{$no}/transfer", [], $this->gw(5))->assertOk()->assertJsonPath('data.recharge_no', $rc);
        $this->assertGreaterThan(now()->addDays(5), \Illuminate\Support\Carbon::parse(DB::table('orders')->where('order_no', $no)->value('expires_at')));
        $this->postJson("/api/v1/billing/recharges/{$rc}/receipt", ['url' => 'https://oss.example/r.png'], $this->gw(5))->assertOk();
        // 订单过期了也不关（回单在审）
        DB::table('orders')->where('order_no', $no)->update(['expires_at' => now()->subMinute()]);
        $this->artisan('billing:pay-timeout')->assertExitCode(0);
        $this->assertSame('PENDING', DB::table('orders')->where('order_no', $no)->value('status'));
        $this->postJson("/api/v1/billing/admin/transfers/{$rc}/approve", ['remark' => 'ok'], $this->admin())->assertOk();
        $o = DB::table('orders')->where('order_no', $no)->first();
        $this->assertSame('PAID', $o->status);
        $this->assertSame(20000, (int) $o->paid_cash_cents);
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
        // 非市场订单不能走这个口
        $this->postJson('/api/v1/billing/orders/NOPE/transfer', [], $this->gw(5))->assertStatus(404);
    }

    public function test_timeout_close_and_cancel_notify_market(): void
    {
        $a = $this->marketOrder(5, 'MO-C1')->json('data.order_no');
        $b = $this->marketOrder(5, 'MO-C2')->json('data.order_no');
        DB::table('orders')->where('order_no', $a)->update(['expires_at' => now()->subMinute()]);
        $this->artisan('billing:pay-timeout')->assertExitCode(0);
        $this->assertSame('CLOSED', DB::table('orders')->where('order_no', $a)->value('status'));
        $this->assertDatabaseHas('market_outbox', ['event_key' => $a.':CLOSED', 'status' => 'PENDING']);
        $this->postJson('/api/v1/internal/billing/market/orders/MO-C2/close', [], $this->mh())->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->assertDatabaseHas('market_outbox', ['event_key' => $b.':CLOSED']);
        // 关了的单不能付
        $this->fund(5, 100000);
        $this->postJson("/api/v1/billing/orders/{$b}/pay", [], $this->gw(5))->assertStatus(409);

        // 回调重试到 DEAD + 告警
        config(['billing.market.callback_url' => 'http://market.test/cb', 'billing.market.callback_token' => 'mtok', 'billing.market.callback_backoff_minutes' => [1, 1]]);
        Http::fake(['market.test/*' => Http::response('boom', 500)]);
        $this->artisan('billing:market-outbox')->assertExitCode(0);
        DB::table('market_outbox')->update(['next_at' => now()->subMinute()]);
        $this->artisan('billing:market-outbox')->assertExitCode(0);
        $this->assertSame('DEAD', DB::table('market_outbox')->where('event_key', $a.':CLOSED')->value('status'));
        $this->assertDatabaseHas('alerts', ['type' => 'MARKET_OUTBOX_DEAD']);
    }

    public function test_auto_renew_pays_cash_only(): void
    {
        $renew = fn (string $mno, int $amt) => $this->postJson('/api/v1/internal/billing/market/orders', [
            'company_id' => 5, 'type' => 'MARKET_RENEW', 'market_order_no' => $mno, 'amount_cents' => $amt, 'auto_renew' => true,
            'lines' => [['alloc_cents' => $amt, 'owner_partner_id' => 501, 'partner_company_id' => 7]],
        ], $this->mh());
        $this->fund(5, 5000, 9000);
        $no = $renew('MR-1', 5000)->assertOk()->json('data.order_no');
        $this->postJson('/api/v1/internal/billing/market/orders/MR-1/auto-pay', [], $this->mh())->assertOk()
            ->assertJsonPath('data.status', 'PAID')->assertJsonPath('data.paid_gift_cents', 0)->assertJsonPath('data.paid_cash_cents', 5000);
        // 现金不够：失败 + 告警，订单还在
        $renew('MR-2', 5000)->assertOk();
        $this->postJson('/api/v1/internal/billing/market/orders/MR-2/auto-pay', [], $this->mh())->assertStatus(402);
        $this->assertDatabaseHas('alerts', ['type' => 'MARKET_AUTO_RENEW_FAILED']);
        // 不是自动续费单不能代扣
        $this->marketOrder(5, 'MR-3', 100, [['alloc_cents' => 100]])->assertOk();
        $this->postJson('/api/v1/internal/billing/market/orders/MR-3/auto-pay', [], $this->mh())->assertStatus(409);
        $this->assertSame('PAID', DB::table('orders')->where('order_no', $no)->value('status'));
    }

    public function test_invoice_request_after_paid(): void
    {
        $no = $this->paidMarketOrder(5, 'MO-I');
        $this->postJson('/api/v1/internal/billing/market/orders/MO-I/invoice-request', ['title' => '某某公司', 'tax_no' => '91310000X'], $this->mh())->assertOk()
            ->assertJsonPath('data.order_no', $no);
        $this->assertSame('某某公司', DB::table('orders')->where('order_no', $no)->value('invoice_title'));
        $this->marketOrder(5, 'MO-I2')->assertOk();
        $this->postJson('/api/v1/internal/billing/market/orders/MO-I2/invoice-request', [], $this->mh())->assertStatus(409);
    }

    public function test_check_batch_aggregates_per_meter(): void
    {
        $this->putOn(5, 'BASIC'); // max_cube_systems = 3
        $r = $this->postJson('/api/v1/internal/billing/check-batch', ['company_id' => 5, 'items' => [
            ['meter' => 'max_cube_systems', 'qty' => 1, 'current' => 1], ['meter' => 'max_cube_systems', 'qty' => 1],
        ]], $this->internal(5))->assertOk()->assertJsonPath('data.allowed', true);
        $this->assertCount(1, $r->json('data.items'));
        $this->assertSame(2, (int) $r->json('data.items.0.qty'));
        $r = $this->postJson('/api/v1/internal/billing/check-batch', ['company_id' => 5, 'items' => [
            ['meter' => 'max_cube_systems', 'qty' => 2, 'current' => 2], ['meter' => 'ai_points', 'qty' => 1],
        ]], $this->mh())->assertOk()->assertJsonPath('data.allowed', false)->assertJsonPath('data.items.0.allowed', false)
            ->assertJsonPath('data.items.1.allowed', true);
        $this->assertNotEmpty($r->json('data.items.0.code'));
        $this->postJson('/api/v1/internal/billing/check-batch', ['items' => [['meter' => 'ai_points']]], $this->internal(0))->assertStatus(422);
    }
}
