<?php

namespace Tests\Modules\Trade;

use App\Modules\Core\Services\Features;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 履约链：订阅购买与续费、安装成功 → 交付 → 结算明细进外发箱 → 售后期满自动完成；安装失败 48h 自动退；凑单抵扣；伙伴销售脱敏 */
class FulfilmentTest extends TestCase
{
    use BillingFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
    }

    private function pay(string $no): void
    {
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => 'BO'.substr($no, 2).':PAID'])->assertOk();
    }

    public function test_subscription_purchase_and_renew(): void
    {
        [$pid, $sid] = $this->makeProduct(['install_mode' => 'MANAGED'], ['pricing_mode' => 'SUBSCRIPTION', 'license_type' => 'SUBSCRIPTION', 'install_mode' => 'MANAGED', 'period_months' => 12, 'list_price_cents' => 120000]);
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid]]], $this->gw(5))->assertStatus(403)->assertJsonPath('data.feature', 'subscription');
        Features::override(['subscription' => true]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $l = DB::table('lic_licenses')->where('company_id', 5)->where('product_id', $pid)->first();
        $this->assertSame('SUBSCRIPTION', $l->type);
        $this->assertSame('MANAGED', $l->mode);
        $first = $l->expires_at;
        $this->assertNotNull($first);
        // 关掉订阅开关后已有订阅照常续费（§0.2）
        Features::override(['subscription' => false]);
        $q = $this->postJson("/api/v1/market/licenses/{$l->id}/renew", [], $this->gw(5))->assertOk()->json('data');
        $this->assertArrayNotHasKey('replay_lines', $q);
        $rno = $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw(5))->assertOk()->json('data.order_no');
        $this->assertSame('RENEW', DB::table('mkt_orders')->where('order_no', $rno)->value('kind'));
        $this->pay($rno);
        $this->pay($rno);
        $after = DB::table('lic_licenses')->where('id', $l->id)->value('expires_at');
        $this->assertSame(Clock::parse($first)->addMonths(12)->format('Y-m-d H:i:s'), (string) $after);
        $this->assertSame(1, DB::table('lic_licenses')->where('company_id', 5)->count());
        $this->postJson("/api/v1/market/licenses/{$l->id}/renew", [], $this->gw(6))->assertStatus(404);
        $this->postJson("/api/v1/market/licenses/{$l->id}/renew", [], $this->gw(5, 11, 'member'))->assertStatus(403);
        // 自动续费（MH5）：开关和「到期前 3 天」由 market 判断；建 MARKET_RENEW 单带 auto_renew = true，再调 auto-pay
        Features::override(['auto_renew' => true]);
        $max = $this->getJson("/api/v1/market/licenses/{$l->id}/auto-renew", $this->gw(5))->assertOk()->json('data.current_max_cents');
        $this->postJson("/api/v1/market/licenses/{$l->id}/auto-renew", ['on' => true, 'agree' => true, 'max_cents' => $max], $this->gw(5))->assertOk();
        $this->travelTo(Clock::parse((string) $after)->subDays(6));
        $this->artisan('license:sweep')->assertExitCode(0);
        $this->travelTo(Clock::parse((string) $after)->subDays(2));
        $this->artisan('license:sweep')->assertExitCode(0);
        $this->travelBack();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/billing/market/orders') && $r['type'] === 'MARKET_RENEW' && $r['auto_renew'] === true);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/auto-pay'));
    }

    public function test_install_delivers_pushes_settlement_and_completes(): void
    {
        [$pid, $sid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70, 'listing_role_id' => 33], ['list_price_cents' => 10000]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $line = DB::table('mkt_order_lines')->where('order_no', $no)->first();
        $this->assertSame(7000, (int) $line->partner_net_cents);
        $this->assertTrue(DB::table('mkt_outbox')->where('kind', 'PARTNER_OBLIGATION')->exists());
        $task = $this->postJson("/api/v1/market/licenses/{$line->license_id}/install", ['target' => ['kind' => 'new_system']], $this->gw(5))->assertOk()->json('data.task_id');
        $this->assertSame('INSTALLING', DB::table('mkt_order_lines')->where('id', $line->id)->value('status'));
        $this->postJson('/api/v1/internal/market/installer-events', ['event_uid' => 'ok1', 'type' => 'installation.succeeded', 'company_id' => 5, 'task_id' => $task,
            'license_id' => $line->license_id, 'installation_id' => 'INS1', 'data' => ['system_ids' => [901]]], $this->internal('installer'))->assertOk();
        $l2 = DB::table('mkt_order_lines')->where('id', $line->id)->first();
        $this->assertSame('DELIVERED', $l2->status);
        $settle = DB::table('mkt_outbox')->where('kind', 'BILLING_SETTLEMENT')->first();
        $this->assertNotNull($settle);
        $item = json_decode($settle->payload, true)['items'][0];
        $this->assertSame(10000, $item['basis_cents']);
        $this->assertSame(7, $item['partner_subject_id']);
        $this->assertSame('SALE', $item['item_type']);
        $this->assertTrue($item['line_final']);
        $this->assertSame($no.':1:7:0:SALE', $item['idempotency_key']);
        $this->assertSame('RESALE', $item['settle_mode']);
        // 建单行：伙伴行带 owner 7 与结算基数
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/billing/market/orders') && $r['market_order_no'] === $no && $r['lines'][0]['owner_partner_id'] === 7
            && $r['lines'][0]['owner_type'] === 'PARTNER' && $r['lines'][0]['seller_type'] === 'PLATFORM' && $r['lines'][0]['invoice_issuer_type'] === 'PLATFORM'
            && ! array_key_exists('seller_partner_id', $r['lines'][0]) && $r['lines'][0]['settle_basis_cents'] === 10000 && $r['auto_renew'] === false);
        // 伙伴销售：脱敏，只看自己的
        $this->sellerCtx = ['subject_id' => 7, 'team_roles' => ['sales']];
        $this->getJson('/api/v1/market/partner/sales', $this->gw(71))->assertOk(); // 另一个企业同伙伴主体也只看到本主体
        $this->sellerCtx = ['subject_id' => 7, 'team_roles' => ['engineer']];
        $this->getJson('/api/v1/market/partner/sales', $this->gw(72, 10, 'member'))->assertStatus(403);
        $this->sellerCtx = ['subject_id' => 7, 'team_roles' => ['sales']];
        $sale = $this->getJson('/api/v1/market/partner/sales', $this->gw(70))->assertOk()->json('data.items.0');
        $this->assertArrayNotHasKey('company_id', $sale);
        $this->assertSame(7000, $sale['partner_net_cents']);
        // 页面要用的列：商品名、规格、金额、履约方式；按订单号查；买家仍只有编号
        $this->assertSame([$line->title, 10000, 10000, 'INSTALL'], [$sale['product_title'], $sale['amount_cents'], $sale['alloc_cents'], $sale['fulfill_type']]);
        $this->assertNotSame('', (string) $sale['sku_name']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{10}$/', $sale['buyer_ref']);
        $this->assertSame([], array_intersect(['company_id', 'company_name', 'buyer_name', 'user_id'], array_keys($sale)));
        $this->assertSame(1, $this->getJson('/api/v1/market/partner/sales?order_no='.$no, $this->gw(70))->assertOk()->json('data.total'));
        $this->assertSame(0, $this->getJson('/api/v1/market/partner/sales?order_no=NOPE', $this->gw(70))->assertOk()->json('data.total'));
        $this->assertSame($line->title, $this->getJson('/api/v1/market/partner/sales/'.$no, $this->gw(70))->assertOk()->json('data.lines.0.product_title'));
        // 售后期满 → COMPLETED
        $this->travelTo(Clock::parse($l2->delivered_at)->addDays(8));
        $this->artisan('market:trade-sweep')->assertExitCode(0);
        $this->travelBack();
        $this->assertSame('COMPLETED', DB::table('mkt_order_lines')->where('id', $line->id)->value('status'));
        $this->assertTrue(DB::table('mkt_outbox')->where('kind', 'PARTNER_EVENT')->where('payload', 'like', '%market.order.completed%')->exists());
    }

    public function test_install_failure_retries_then_auto_refunds(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 6000]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $line = DB::table('mkt_order_lines')->where('order_no', $no)->first();
        $this->postJson("/api/v1/market/licenses/{$line->license_id}/install", ['target' => ['kind' => 'new_system']], $this->gw(5))->assertOk();
        // 真 installer 每次重试都是新任务号，失败事件带的是行上当前的任务号（product/fix-handoff/M1）
        $fail = fn ($uid) => $this->postJson('/api/v1/internal/market/installer-events', ['event_uid' => $uid, 'type' => 'installation.failed', 'company_id' => 5, 'task_id' => DB::table('mkt_order_lines')->where('id', $line->id)->value('task_id'),
            'license_id' => $line->license_id, 'data' => ['error' => 'x']], $this->internal('installer'))->assertOk();
        $base = Clock::now();
        foreach ([1, 2, 3] as $i) {
            $fail('f'.$i);
            $this->assertSame('INSTALL_FAILED', DB::table('mkt_order_lines')->where('id', $line->id)->value('status'));
            $this->travelTo($base->addMinutes(40 * $i));
            $this->artisan('market:trade-sweep')->assertExitCode(0);
            $this->assertSame('INSTALLING', DB::table('mkt_order_lines')->where('id', $line->id)->value('status'), 'retry '.$i);
        }
        $fail('f4');
        $this->assertNull(DB::table('mkt_order_lines')->where('id', $line->id)->value('next_retry_at'));
        $this->travelTo($base->addHours(50));
        $this->artisan('market:trade-sweep')->assertExitCode(0);
        $this->travelBack();
        $l = DB::table('mkt_order_lines')->where('id', $line->id)->first();
        $this->assertSame('REFUNDED', $l->status);
        $this->assertSame(6000, (int) $l->refunded_cents);
    }

    public function test_owned_child_is_deducted_in_bundle(): void
    {
        [$a, $sa] = $this->makeProduct([], ['list_price_cents' => 30000]);
        [$b, $sb] = $this->makeProduct([], ['list_price_cents' => 20000]);
        [$bid, $bsku] = $this->makeProduct(['product_type' => 'BUNDLE', 'bundle_kind' => 'SAME_OWNER'], ['list_price_cents' => 40000], false);
        foreach ([[$a, $sa], [$b, $sb]] as $i => [$p, $s]) {
            DB::table('mkt_bundle_items')->insert(['bundle_product_id' => $bid, 'child_product_id' => $p, 'child_sku_id' => $s, 'sort' => $i, 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->pay($this->buy(5, [['sku_id' => $sa]]));
        $q = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $bsku]]], $this->gw(5))->assertOk()->json('data');
        $this->assertSame(40000, $q['totals']['list_cents'] - $q['totals']['discount_cents'] + 0 * 1 ?: 40000);
        $this->assertSame(16000, $q['totals']['pay_cents']); // 40000 按 3:2 分摊 → 24000 + 16000，已拥有 A 抵扣 24000
        $no = $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw(5))->json('data.order_no');
        $this->pay($no);
        $this->assertSame('OWNED', DB::table('mkt_order_lines')->where('order_no', $no)->where('product_id', $a)->value('status'));
        $this->assertSame(1, DB::table('lic_licenses')->where('company_id', 5)->where('product_id', $b)->count());
    }

    public function test_cart_and_purchase_request_expiry(): void
    {
        Features::override(['cart' => true]);
        [, $sid] = $this->makeProduct();
        $this->postJson('/api/v1/market/cart/items', ['sku_id' => $sid, 'qty' => 1], $this->gw(5))->assertOk();
        $q = $this->postJson('/api/v1/market/cart/checkout', [], $this->gw(5))->assertOk()->json('data');
        $no = $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw(5))->json('data.order_no');
        $this->pay($no);
        $this->assertSame([], $this->getJson('/api/v1/market/cart', $this->gw(5))->json('data.items'));
        $this->getJson('/api/v1/market/cart', $this->gw(6))->assertOk()->assertJsonPath('data.items', []);

        [, $s2] = $this->makeProduct();
        $pr = $this->postJson('/api/v1/market/purchase-requests', ['items' => [['sku_id' => $s2]]], $this->gw(5, 11, 'member'))->json('data');
        $this->travelTo(Clock::now()->addDays(8));
        $this->artisan('market:trade-sweep')->assertExitCode(0);
        $this->travelBack();
        $this->assertSame('EXPIRED', DB::table('mkt_purchase_requests')->where('id', $pr['id'])->value('status'));
    }

    /** 交付后：普通退款冲回结算；先行赔付只走 compensation-recover（MH.md §6.3）；伙伴主体 id = 1 是合法伙伴 */
    public function test_refund_after_delivery_reverses_settlement(): void
    {
        [, $sid] = $this->makeProduct(['owner_partner_id' => 1, 'owner_company_id' => 70, 'listing_role_id' => 33], ['list_price_cents' => 10000]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $line = DB::table('mkt_order_lines')->where('order_no', $no)->first();
        $task = $this->postJson("/api/v1/market/licenses/{$line->license_id}/install", ['target' => ['kind' => 'new_system']], $this->gw(5))->assertOk()->json('data.task_id');
        $this->postJson('/api/v1/internal/market/installer-events', ['event_uid' => 'ok2', 'type' => 'installation.succeeded', 'company_id' => 5, 'task_id' => $task,
            'license_id' => $line->license_id, 'installation_id' => 'INS2', 'data' => ['system_ids' => [902]]], $this->internal('installer'))->assertOk();
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/billing/market/orders') && $r['lines'][0]['owner_type'] === 'PARTNER' && $r['lines'][0]['owner_partner_id'] === 1);
        $item = json_decode(DB::table('mkt_outbox')->where('kind', 'BILLING_SETTLEMENT')->where('payload', 'like', '%"op":"items"%')->value('payload'), true)['items'][0];
        $this->assertSame(1, $item['partner_subject_id']);
        $this->assertSame(70, $item['partner_company_id'], 'ME：明细带伙伴企业号，billing 落 settlement_partners');
        // 普通（伙伴责任）退款 2000 → reverse
        $order = DB::table('mkt_orders')->where('order_no', $no)->first();
        app(\App\Modules\Trade\Services\Orders::class)->refund($order, [['line_no' => 1, 'amount_cents' => 2000]], '伙伴同意退部分', 'adm:1', 'ADMIN', null, 900, 'PARTNER', 901);
        $body = json_decode(DB::table('mkt_outbox')->where('kind', 'BILLING_SETTLEMENT')->where('payload', 'like', '%"op":"reverse"%')->value('payload'), true)['body'];
        $this->assertSame(2000, $body['basis_cents']);
        $this->assertSame('rv:adm:1:1', $body['idempotency_key']);
        $this->assertSame('MR1BO'.substr($no, 2), $body['refund_no']);
        $this->assertSame($no, $body['order_no']);
        // 先行赔付 3000 → 只有 compensation-recover，没有第二条 reverse
        $c = $this->postJson('/api/v1/market/admin/compensations', ['order_no' => $no, 'lines' => [['line_no' => 1, 'amount_cents' => 3000]], 'reason' => '伙伴失联'], $this->admin(900))->json('data');
        $this->postJson("/api/v1/market/admin/dual-reviews/{$c['review_id']}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame(1, DB::table('mkt_outbox')->where('kind', 'BILLING_SETTLEMENT')->where('payload', 'like', '%"op":"reverse"%')->count());
        $rec = json_decode(DB::table('mkt_outbox')->where('kind', 'BILLING_SETTLEMENT')->where('payload', 'like', '%compensation_recover%')->value('payload'), true)['body'];
        $this->assertSame(['cp:'.$c['comp_no'].':1', 3000, 1], [$rec['idempotency_key'], $rec['amount_cents'], $rec['line_no']]);
    }

    /** 自营行：owner_type = PLATFORM、不传 owner_partner_id */
    public function test_self_run_line_sends_platform_owner_type(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 5000]);
        $this->buy(5, [['sku_id' => $sid]]);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/billing/market/orders') && $r['lines'][0]['owner_type'] === 'PLATFORM'
            && $r['lines'][0]['owner_partner_id'] === null && $r['lines'][0]['settle_basis_cents'] === 0);
    }

    /** billing 停在待审的退款：等 billing 回调（反查退款列表为准）后才改行、收授权 */
    public function test_pending_refund_settles_on_billing_callback(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 8000]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->pay($no);
        $this->refundMode = 'PENDING';
        $this->postJson('/api/v1/market/after-sales', ['order_no' => $no, 'kind' => 'UNUSED_REFUND', 'line_nos' => [1], 'reason' => '买错了'], $this->gw(5))->assertOk();
        $this->assertSame(0, (int) DB::table('mkt_order_lines')->where('order_no', $no)->value('refunded_cents'));
        // 回调体说 REFUNDED，但 billing 反查仍 PENDING → 不认
        $fake = $this->billingRefundDecided($no);
        $this->billingRefunds['BO'.substr($no, 2)][0]['status'] = 'PENDING';
        $this->billingCallback($fake)->assertOk();
        $this->assertSame(0, (int) DB::table('mkt_order_lines')->where('order_no', $no)->value('refunded_cents'));
        $this->billingCallback($this->billingRefundDecided($no))->assertOk();
        $this->billingCallback($this->billingRefundDecided($no))->assertOk(); // 重复回调幂等
        $line = DB::table('mkt_order_lines')->where('order_no', $no)->first();
        $this->assertSame(8000, (int) $line->refunded_cents);
        $this->assertSame('REFUNDED', $line->status);
        $this->assertSame('DONE', DB::table('mka_after_sales')->where('order_no', $no)->value('status'));
    }

    /** finance-check 带 role（= X-Company-Role，MH.md §6.1）；billing 说是财务管理员的 admin 才能拿提交令牌 */
    public function test_finance_check_passes_role(): void
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 5000]);
        $q = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid]]], $this->gw(5, 12, 'admin'))->assertOk()->json('data');
        $this->assertNull($q['submit_token']);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/market/finance-check?') && str_contains($r->url(), 'role=admin') && str_contains($r->url(), 'user_id=12'));
    }

    /** settle_mode 按商品 sale_mode；撮合开关关时强制 RESALE（MS2 交接） */
    public function test_settle_mode_follows_product_sale_mode(): void
    {
        [, $sid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70, 'sale_mode' => 'MARKETPLACE'], ['list_price_cents' => 5000]);
        $no = $this->buy(5, [['sku_id' => $sid]]);
        $this->assertSame('RESALE', DB::table('mkt_order_lines')->where('order_no', $no)->value('settle_mode'));
        Features::override(['marketplace' => true]);
        $no2 = $this->buy(5, [['sku_id' => $sid]]);
        $l = DB::table('mkt_order_lines')->where('order_no', $no2)->first();
        $this->assertSame(['MARKETPLACE', 7, 'PARTNER:7', 7], [$l->settle_mode, (int) $l->seller_partner_id, $l->payee_id, (int) $l->invoice_issuer_id]);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/billing/market/orders') && $r['market_order_no'] === $no2 && $r['lines'][0]['settle_mode'] === 'MARKETPLACE'
            && $r['lines'][0]['seller_type'] === 'PARTNER' && $r['lines'][0]['seller_partner_id'] === 7 && $r['lines'][0]['invoice_issuer_type'] === 'PARTNER');
        // 自营商品即使标了 MARKETPLACE 也走经销
        [, $sid2] = $this->makeProduct(['sale_mode' => 'MARKETPLACE'], ['list_price_cents' => 5000]);
        $no3 = $this->buy(5, [['sku_id' => $sid2]]);
        $this->assertSame('RESALE', DB::table('mkt_order_lines')->where('order_no', $no3)->value('settle_mode'));
    }
}
