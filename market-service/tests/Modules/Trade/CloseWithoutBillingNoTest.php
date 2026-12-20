<?php

namespace Tests\Modules\Trade;

use App\Modules\Core\Services\Features;
use App\Modules\Trade\Services\Orders;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 建单应答丢了、本地没有 billing 单号时的关单（product/fix-handoff/M1 §11）：先反查再关；迟到的单也要关掉；付了钱的照常开通、能原路退 */
class CloseWithoutBillingNoTest extends TestCase
{
    use BillingFake;

    private ?\Closure $onCreate = null;

    private ?\Closure $onLookup = null;

    private string $coupon = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->intercept = function ($r) {
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/billing/market/orders')) {
                return $this->onCreate !== null ? ($this->onCreate)($r) : null;
            }

            return $r->method() === 'GET' && preg_match('#/billing/market/orders/MO\w+$#', $r->url()) && $this->onLookup !== null ? ($this->onLookup)($r) : null;
        };
        $this->fakeServices();
        Features::override(['coupon' => true]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    /** 用了券的订单，建单没拿到应答。$arrived：billing 其实已经建好了单 */
    private function lostOrder(bool $arrived): string
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 50000]);
        $camp = (int) DB::table('mkc_campaigns')->insertGetId(['code' => 'C'.bin2hex(random_bytes(4)), 'kind' => 'COUPON', 'name' => '券', 'bearer' => 'PLATFORM', 'status' => 'ACTIVE',
            'rules' => json_encode(['type' => 'AMOUNT', 'value' => 1000]), 'created_at' => now(), 'updated_at' => now()]);
        $this->coupon = $this->postJson("/api/v1/market/coupons/campaigns/{$camp}/claim", [], $this->gw(5))->assertOk()->json('data.coupon_no');
        $token = $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid]], 'coupon_nos' => [$this->coupon]], $this->gw(5))->assertOk()->json('data.submit_token');
        if ($arrived) {
            $this->createLost = 1;
        } else {
            $this->onCreate = fn () => Http::response('', 502);
        }
        $this->postJson('/api/v1/market/orders', ['submit_token' => $token], $this->gw(5))->assertStatus(503);
        $this->onCreate = null;
        $o = DB::table('mkt_orders')->orderByDesc('id')->first();
        $this->assertSame(['PENDING_PAY', null, 49000], [$o->status, $o->billing_order_no, (int) $o->pay_cents]);

        return (string) $o->order_no;
    }

    /** 建单请求迟到：现在才在 billing 建成 */
    private function arrive(string $no, array $extra = []): void
    {
        $bo = 'BO'.substr($no, 2);
        $this->billingOrders[$bo] = $extra + ['order_no' => $bo, 'ref_id' => $no, 'company_id' => 5, 'amount_cents' => 49000, 'status' => 'PENDING'];
    }

    private function row(string $no): object
    {
        return DB::table('mkt_orders')->where('order_no', $no)->first();
    }

    private function cancel(string $no)
    {
        return $this->postJson("/api/v1/market/orders/{$no}/cancel", [], $this->gw(5));
    }

    private function sweep(): void
    {
        $this->artisan('market:trade-sweep')->assertExitCode(0);
    }

    private function couponStatus(): string
    {
        return (string) DB::table('mkc_coupons')->where('coupon_no', $this->coupon)->value('status');
    }

    private function billingStatus(string $no): string
    {
        return (string) ($this->billingOrders['BO'.substr($no, 2)]['status'] ?? '');
    }

    private function assertOpenedOnce(string $no): void
    {
        $this->assertSame('BO'.substr($no, 2), $this->row($no)->billing_order_no);
        $this->assertNotNull($this->row($no)->paid_at);
        $this->assertSame('TO_INSTALL', DB::table('mkt_order_lines')->where('order_no', $no)->value('status'));
        $this->assertSame(1, DB::table('lic_licenses')->where('company_id', 5)->count());
    }

    /** billing 其实有单：取消时存回单号，两边一起关 */
    public function test_cancel_finds_the_billing_order_first(): void
    {
        $no = $this->lostOrder(true);
        $this->cancel($no)->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->assertSame('CLOSED', $this->billingStatus($no));
        $this->assertSame('BO'.substr($no, 2), $this->row($no)->billing_order_no);
        $this->assertSame('UNUSED', $this->couponStatus());
    }

    /** 没人点取消：定时任务先补回单号，再按超时走正常关单 */
    public function test_sweep_recovers_number_then_times_out(): void
    {
        $no = $this->lostOrder(true);
        $this->sweep();
        $this->assertSame(['PENDING_PAY', 'BO'.substr($no, 2)], [$this->row($no)->status, $this->row($no)->billing_order_no]);
        $this->travel(31)->minutes();
        $this->sweep();
        $this->assertSame(['CLOSED', 'CLOSED'], [$this->row($no)->status, $this->billingStatus($no)]);
    }

    /** billing 明确没有这张单：只关本地、退券，不发关单请求 */
    public function test_definitely_missing_closes_locally(): void
    {
        $no = $this->lostOrder(false);
        $this->cancel($no)->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->assertSame('UNUSED', $this->couponStatus());
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/close'));
    }

    /** 查询失败或看不懂：不关、不退券；恢复后再关。不带 billing 错误码的 404 也算看不懂 */
    public function test_unclear_answer_keeps_order_and_coupon(): void
    {
        $no = $this->lostOrder(true);
        $this->travel(31)->minutes();
        foreach ([fn () => Http::response('', 502), fn () => Http::response('<html>404</html>', 404), fn () => Http::response(['code' => 'OK', 'data' => []]),
            fn () => Http::response(['code' => 'FORBIDDEN', 'message' => 'x'], 403), fn () => throw new ConnectionException('timeout')] as $i => $answer) {
            $this->onLookup = $answer;
            $this->assertGreaterThanOrEqual(400, $this->cancel($no)->status(), "第 {$i} 种");
            $this->sweep();
            $this->assertSame(['PENDING_PAY', 'LOCKED', 'PENDING'], [$this->row($no)->status, $this->couponStatus(), $this->billingStatus($no)], "第 {$i} 种");
        }
        $this->onLookup = null;
        $this->sweep();
        $this->assertSame(['CLOSED', 'UNUSED', 'CLOSED'], [$this->row($no)->status, $this->couponStatus(), $this->billingStatus($no)]);
    }

    /** 查到的单金额对不上：拦住，不存单号也不关 */
    public function test_mismatched_billing_order_is_not_adopted(): void
    {
        $no = $this->lostOrder(false);
        $this->arrive($no, ['amount_cents' => 1]);
        $this->cancel($no)->assertStatus(409)->assertJsonPath('code', 'BILLING_MISMATCH');
        $this->assertSame(['PENDING_PAY', null, 'LOCKED'], [$this->row($no)->status, $this->row($no)->billing_order_no, $this->couponStatus()]);
    }

    /** 关单时客户已经付了：转开通，不关 */
    public function test_already_paid_is_opened_and_refundable(): void
    {
        $no = $this->lostOrder(true);
        $this->billingPaid($no);
        $this->cancel($no)->assertOk()->assertJsonPath('data.status', 'PAID');
        $this->assertOpenedOnce($no);
        $this->assertSame('USED', $this->couponStatus());
        // 有单号，退款才会真的到 billing 原路退
        app(Orders::class)->refund($this->row($no), [['line_no' => 1]], '退', 'rk-lost', 'AFTERSALE', null, 900, 'PLATFORM', 901);
        $this->assertSame([49000], array_column($this->billingRefunds['BO'.substr($no, 2)] ?? [], 'amount_cents'));
        $this->assertSame(49000, (int) $this->row($no)->refunded_cents);
    }

    /** 本地关了以后建单请求才到：定时任务把那张单也关掉；关不掉就下一轮再关 */
    public function test_late_billing_order_is_closed_by_sweep(): void
    {
        $no = $this->lostOrder(false);
        $this->cancel($no)->assertOk();
        $this->sweep();
        $this->assertNull($this->row($no)->billing_order_no);
        $this->arrive($no);
        $this->closeRefused = ['*'];
        $this->sweep();
        $this->assertSame(['PENDING', null], [$this->billingStatus($no), $this->row($no)->billing_order_no]);
        $this->closeRefused = [];
        $this->sweep();
        $this->assertSame(['CLOSED', 'CLOSED', 'BO'.substr($no, 2)], [$this->row($no)->status, $this->billingStatus($no), $this->row($no)->billing_order_no]);
    }

    /** 迟到的单被付了、通知又丢了：定时任务查到后照常开通，只开一次 */
    public function test_late_billing_order_paid_is_opened_once(): void
    {
        $no = $this->lostOrder(false);
        $this->cancel($no)->assertOk();
        $this->arrive($no);
        $this->billingPaid($no);
        $this->sweep();
        $this->sweep();
        $this->assertOpenedOnce($no);
    }

    /** 同上，但是靠 billing 的付款通知：单号一起补上 */
    public function test_paid_callback_on_closed_order_stores_number(): void
    {
        $no = $this->lostOrder(false);
        $this->cancel($no)->assertOk();
        $this->arrive($no);
        $this->billingPaid($no);
        $cb = ['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => 'late'];
        $this->billingCallback($cb)->assertOk();
        $this->billingCallback($cb)->assertOk();
        $this->assertOpenedOnce($no);
    }

    /** 迟到的单上客户已经交了转账回单：不关，审核通过后开通；转账通知不会把已关的订单改回待付 */
    public function test_late_order_under_transfer_review_is_not_closed(): void
    {
        $no = $this->lostOrder(false);
        $this->cancel($no)->assertOk();
        $this->arrive($no, ['transfer_open' => true, 'transfer_reviewing' => true]);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'TRANSFER', 'event_key' => 't1'])->assertOk();
        $this->sweep();
        $this->assertSame(['CLOSED', 'PENDING'], [$this->row($no)->status, $this->billingStatus($no)]);
        $this->billingPaid($no);
        $this->sweep();
        $this->assertOpenedOnce($no);
    }

    /** 刚查完「没有」，另一个请求的建单应答就到了并存下单号：不能只关本地 */
    public function test_number_arriving_right_after_lookup(): void
    {
        $no = $this->lostOrder(false);
        $this->onLookup = function () use ($no) {
            $this->arrive($no);
            DB::table('mkt_orders')->where('order_no', $no)->update(['billing_order_no' => 'BO'.substr($no, 2)]);

            return Http::response(['code' => 'NOT_FOUND', 'message' => '订单不存在'], 404);
        };
        $this->cancel($no)->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->assertSame('CLOSED', $this->billingStatus($no));
    }

    /** 客户点「去支付」，建单途中订单被关了：应答回来后把新建的单关掉，并告诉客户订单已关闭 */
    public function test_order_closed_while_creating_bill(): void
    {
        $no = $this->lostOrder(false);
        $this->onCreate = function () use ($no) {
            app(Orders::class)->close($this->row($no), '另一个窗口取消');

            return null;
        };
        $this->postJson("/api/v1/market/orders/{$no}/pay", [], $this->gw(5))->assertStatus(409)->assertJsonPath('data.state', 'CLOSED');
        $this->assertSame(['CLOSED', 'CLOSED', 'BO'.substr($no, 2)], [$this->row($no)->status, $this->billingStatus($no), $this->row($no)->billing_order_no]);
    }

    /** 超过 24 小时的不再反查（之后靠 billing 自己的 30 分钟过期和付款通知兜底） */
    public function test_recheck_stops_after_a_day(): void
    {
        $no = $this->lostOrder(false);
        $this->cancel($no)->assertOk();
        $this->travel(25)->hours();
        $n = 0;
        $this->onLookup = function () use (&$n) {
            $n++;

            return null;
        };
        $this->sweep();
        $this->assertSame(0, $n);
    }
}
