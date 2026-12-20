<?php

namespace Tests\Feature;

use App\Billing\Market\MarketOrderService;
use App\Billing\Reconciler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 应用市场订单的付款期限（product/fix-handoff/M1 问题 2）：选对公转账后按长期限保留；超时关单不误伤；关单后到账有提醒 */
class MarketTransferDeadlineTest extends TestCase
{
    use MarketHelpers;

    private function order(string $mno, int $cents = 20000): string
    {
        return $this->marketOrder(5, $mno, $cents)->assertOk()->json('data.order_no');
    }

    private function transfer(string $no): string
    {
        return $this->postJson("/api/v1/billing/orders/{$no}/transfer", [], $this->gw(5))->assertOk()->json('data.recharge_no');
    }

    private function receipt(string $rc): void
    {
        $this->postJson("/api/v1/billing/recharges/{$rc}/receipt", ['url' => 'https://oss.example/r.png'], $this->gw(5))->assertOk();
    }

    private function approve(string $rc): void
    {
        $this->postJson("/api/v1/billing/admin/transfers/{$rc}/approve", ['remark' => 'ok'], $this->admin())->assertOk();
    }

    private function orderStatus(string $no): string
    {
        return (string) DB::table('orders')->where('order_no', $no)->value('status');
    }

    /** 余额付款仍是 30 分钟；选对公转账后按配置天数，market 反查能看到转账状态和期限 */
    public function test_transfer_deadline_is_configurable_and_visible_to_market(): void
    {
        config(['billing.transfer_ttl_days' => 9]);
        $no = $this->order('MO-D1');
        $this->assertEqualsWithDelta(30, now()->diffInMinutes(Carbon::parse(DB::table('orders')->where('order_no', $no)->value('expires_at'))), 1);
        $this->getJson('/api/v1/internal/billing/market/orders/MO-D1', $this->mh())->assertOk()->assertJsonPath('data.transfer_open', false);
        $rc = $this->transfer($no);
        $d = $this->getJson('/api/v1/internal/billing/market/orders/MO-D1', $this->mh())->assertOk()->assertJsonPath('data.transfer_open', true)->assertJsonPath('data.transfer_reviewing', false)->json('data');
        $this->assertEqualsWithDelta(9 * 24 * 60, now()->diffInMinutes(Carbon::parse($d['expires_at'])), 2);
        $this->assertTrue(DB::table('market_outbox')->where('ref_no', $no)->where('payload->status', 'TRANSFER')->exists(), '要通知 market 来更新期限');
        $this->receipt($rc);
        $this->getJson('/api/v1/internal/billing/market/orders/MO-D1', $this->mh())->assertJsonPath('data.transfer_reviewing', true);
    }

    /** market 的 30 分钟定时关单撞上「刚选了对公转账」：不能关；买家主动取消照关 */
    public function test_timeout_close_is_refused_while_transfer_is_open(): void
    {
        $no = $this->order('MO-D2');
        $rc = $this->transfer($no);
        $this->postJson('/api/v1/internal/billing/market/orders/MO-D2/close', ['reason' => '超时', 'only_expired' => true], $this->mh())
            ->assertStatus(409)->assertJsonPath('code', 'ORDER_NOT_EXPIRED');
        $this->assertSame('PENDING', $this->orderStatus($no));
        // 到期了但回单在审：也不关；驳回后才关
        $this->receipt($rc);
        DB::table('orders')->where('order_no', $no)->update(['expires_at' => now()->subMinute()]);
        $this->postJson('/api/v1/internal/billing/market/orders/MO-D2/close', ['only_expired' => true], $this->mh())->assertStatus(409);
        $this->artisan('billing:pay-timeout')->assertExitCode(0);
        $this->assertSame('PENDING', $this->orderStatus($no));
        $this->postJson("/api/v1/billing/admin/transfers/{$rc}/reject", ['reason' => '看不清'], $this->admin())->assertOk();
        $this->postJson('/api/v1/internal/billing/market/orders/MO-D2/close', ['only_expired' => true], $this->mh())->assertOk()->assertJsonPath('data.status', 'CLOSED');

        $b = $this->order('MO-D3');
        $this->transfer($b);
        $this->postJson('/api/v1/internal/billing/market/orders/MO-D3/close', ['reason' => '买家取消'], $this->mh())->assertOk()->assertJsonPath('data.status', 'CLOSED');
    }

    /** 关单后才到账：钱在余额里，企业和平台各有一条提醒；重复确认不重复入账、不重复提醒 */
    public function test_money_arriving_after_close_raises_alert_once(): void
    {
        $no = $this->order('MO-D4');
        $rc = $this->transfer($no);
        $this->receipt($rc);
        $this->postJson('/api/v1/internal/billing/market/orders/MO-D4/close', ['reason' => '买家取消'], $this->mh())->assertOk();
        $this->approve($rc);
        $this->approve($rc);
        $this->assertSame('CLOSED', $this->orderStatus($no));
        $this->assertSame(20000, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->assertSame(1, DB::table('alerts')->where('type', 'MARKET_TRANSFER_LATE')->where('company_id', 5)->count());
        $this->assertSame(1, DB::table('alerts')->where('type', 'MARKET_TRANSFER_LATE')->whereNull('company_id')->count());
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
    }

    /** 正常到账自动付掉；重复确认不再扣、不误报「晚到账」 */
    public function test_duplicate_confirmation_is_idempotent(): void
    {
        $no = $this->order('MO-D5');
        $rc = $this->transfer($no);
        $this->receipt($rc);
        $this->approve($rc);
        $this->travel(5)->minutes();
        $this->approve($rc);
        $this->travelBack();
        $this->assertSame('PAID', $this->orderStatus($no));
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->assertSame(0, DB::table('alerts')->where('type', 'MARKET_TRANSFER_LATE')->count());
        $this->assertSame(1, DB::table('market_outbox')->where('event_key', $no.':PAID')->count());
    }

    /** 选了转账又改用余额付：照常能付；之后转账到账进余额并提醒，不会再扣一次 */
    public function test_switch_back_to_balance_then_transfer_arrives(): void
    {
        $no = $this->order('MO-D6');
        $rc = $this->transfer($no);
        $this->receipt($rc);
        $this->fund(5, 20000);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk()->assertJsonPath('data.status', 'PAID');
        $this->travel(1)->minutes();
        $this->approve($rc);
        $this->travelBack();
        $this->assertSame(20000, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->assertSame(1, DB::table('alerts')->where('type', 'MARKET_TRANSFER_LATE')->where('company_id', 5)->count());
    }

    /** 已关闭 / 过期的单不能再生成转账单，也不留没人认的充值单 */
    public function test_transfer_on_closed_order_creates_nothing(): void
    {
        $no = $this->order('MO-D7');
        app(MarketOrderService::class)->close($no);
        $this->postJson("/api/v1/billing/orders/{$no}/transfer", [], $this->gw(5))->assertStatus(409);
        $this->postJson("/api/v1/billing/orders/{$no}/transfer", [], $this->gw(6))->assertStatus(404);
        $this->assertSame(0, DB::table('recharges')->count());
    }
}
