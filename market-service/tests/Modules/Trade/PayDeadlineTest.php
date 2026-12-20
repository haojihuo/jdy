<?php

namespace Tests\Modules\Trade;

use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 付款期限（product/fix-handoff/M1 问题 2）：余额 30 分钟；选对公转账后跟 billing 的期限走 */
class PayDeadlineTest extends TestCase
{
    use BillingFake;

    /** billing 拒绝按超时关单（订单刚选了转账 / 刚到账） */
    private ?\Closure $onClose = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->intercept = function ($r) {
            return str_ends_with($r->url(), '/close') && $this->onClose !== null ? ($this->onClose)($r) : null;
        };
        $this->fakeServices();
    }

    private function order(): string
    {
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 50000]);

        return $this->buy(5, [['sku_id' => $sid]]);
    }

    /** billing 侧：选了对公转账 */
    private function transfer(string $no, bool $reviewing = false, int $days = 7): string
    {
        $until = Clock::now()->addDays($days);
        $k = 'BO'.substr($no, 2);
        $this->billingOrders[$k] = ['transfer_open' => true, 'transfer_reviewing' => $reviewing, 'pay_recharge_no' => 'RC1', 'expires_at' => $until->toIso8601String()] + $this->billingOrders[$k];

        return $until->format('Y-m-d H:i:s');
    }

    private function row(string $no): object
    {
        return DB::table('mkt_orders')->where('order_no', $no)->first();
    }

    private function sweep(): void
    {
        $this->artisan('market:trade-sweep')->assertExitCode(0);
    }

    public function test_balance_order_still_closes_after_30_minutes(): void
    {
        $no = $this->order();
        $this->travel(29)->minutes();
        $this->sweep();
        $this->assertSame('PENDING_PAY', $this->row($no)->status);
        $this->travel(2)->minutes();
        $this->sweep();
        $this->assertSame('CLOSED', $this->row($no)->status);
        $this->travelBack();
    }

    /** 选了对公转账：30 分钟后不关，期限显示成 billing 给的；到期才关，关了退券走原逻辑 */
    public function test_transfer_order_is_kept_until_billing_deadline(): void
    {
        $no = $this->order();
        $until = $this->transfer($no, false, 5);
        $this->travel(31)->minutes();
        $this->sweep();
        $o = $this->row($no);
        $this->assertSame(['PENDING_PAY', $until, 'TRANSFER'], [$o->status, (string) $o->pay_deadline_at, $o->pay_channel]);
        $this->getJson("/api/v1/market/orders/{$no}", $this->gw(5))->assertJsonPath('data.pay_channel', 'TRANSFER')->assertJsonPath('data.pay_deadline_at', $until);
        $this->travel(6)->days();
        $this->sweep();
        $this->assertSame('CLOSED', $this->row($no)->status);
        $this->travelBack();
    }

    /** billing 的通知一到就更新期限；回单在审、驳回，状态跟着走；审核中过了期限也不关 */
    public function test_status_follows_receipt_review(): void
    {
        $no = $this->order();
        $cb = fn () => $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'TRANSFER', 'event_key' => bin2hex(random_bytes(4))])->assertOk();
        $until = $this->transfer($no);
        $cb();
        $this->assertSame(['PENDING_PAY', $until], [$this->row($no)->status, (string) $this->row($no)->pay_deadline_at]);
        $this->transfer($no, true);
        $cb();
        $this->assertSame('TRANSFER_REVIEW', $this->row($no)->status);
        $this->travel(10)->days();
        $this->sweep();
        $this->assertSame('TRANSFER_REVIEW', $this->row($no)->status);
        $this->billingPaid($no);
        $this->sweep();
        $this->assertNotNull($this->row($no)->paid_at);
        $this->travelBack();

        $b = $this->order();
        $this->transfer($b, true);
        $this->sweep();
        $this->assertSame('TRANSFER_REVIEW', $this->row($b)->status);
        $this->transfer($b, false);
        $this->sweep();
        $this->assertSame('PENDING_PAY', $this->row($b)->status, '回单被驳回：客户能重新上传或改用余额');
    }

    /** 关单和选转账 / 到账同时发生：billing 说不能关就不关；billing 说已付就开通 */
    public function test_close_race_follows_billing(): void
    {
        $no = $this->order();
        $refuse = fn ($then) => function () use ($then) {
            $then();

            return Http::response(['code' => 'ORDER_NOT_EXPIRED', 'message' => '没到期'], 409);
        };
        $this->onClose = $refuse(fn () => $this->transfer($no));
        $this->travel(31)->minutes();
        $this->sweep();
        $this->assertSame('PENDING_PAY', $this->row($no)->status);
        $this->assertGreaterThan(Clock::now()->addDays(6)->format('Y-m-d H:i:s'), (string) $this->row($no)->pay_deadline_at);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/close') && $r['only_expired'] === true);

        $b = $this->order();
        $this->onClose = function () use ($b) {
            $this->billingPaid($b);

            return Http::response(['code' => 'STATE_CONFLICT', 'message' => '已付'], 409);
        };
        $this->travel(31)->minutes();
        $this->sweep();
        $this->assertNotNull($this->row($b)->paid_at);
        $this->assertNotSame('CLOSED', $this->row($b)->status);
        $this->travelBack();
    }

    /** 买家取消时 billing 拒绝且仍可付款：本地不能先关，否则之后付了钱没人开通 */
    public function test_cancel_is_not_applied_locally_when_billing_refuses(): void
    {
        $no = $this->order();
        $this->onClose = fn () => Http::response(['code' => 'SOMETHING', 'message' => 'x'], 409);
        $this->postJson("/api/v1/market/orders/{$no}/cancel", [], $this->gw(5))->assertStatus(409);
        $this->assertSame('PENDING_PAY', $this->row($no)->status);
        $this->onClose = null;
        $this->transfer($no);
        $this->postJson("/api/v1/market/orders/{$no}/cancel", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'CLOSED');
    }

    /** 本地已关、billing 却收了款：照常开通，重复回调只开通一次 */
    public function test_paid_after_local_close_is_fulfilled_once(): void
    {
        $no = $this->order();
        $this->postJson("/api/v1/market/orders/{$no}/cancel", [], $this->gw(5))->assertOk();
        $this->billingPaid($no);
        $cb = ['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => 'k'];
        $this->billingCallback($cb)->assertOk();
        $this->billingCallback($cb)->assertOk();
        $this->assertSame('TO_INSTALL', DB::table('mkt_order_lines')->where('order_no', $no)->value('status'));
        $this->assertSame(1, DB::table('lic_licenses')->where('company_id', 5)->count());
    }

    public function test_checkout_tells_pay_limits(): void
    {
        config(['market.trade.transfer_keep_days' => 9]);
        [, $sid] = $this->makeProduct([], ['list_price_cents' => 100]);
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $sid]]], $this->gw(5))->assertOk()
            ->assertJsonPath('data.pay_limits', ['balance_minutes' => 30, 'transfer_days' => 9]);
    }
}
