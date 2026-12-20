<?php

namespace Tests\Modules\License;

use App\Modules\Core\Services\Features;
use App\Modules\License\Services\Licenses;
use App\Support\Clock;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Trade\BillingFake;
use Tests\TestCase;

/** C4 · 自动续费：默认关、明确同意、扣款前提醒、随时关闭、涨价不扣、余额不足、不重复扣款 */
class AutoRenewTest extends TestCase
{
    use BillingFake;

    private int $sku;

    private int $lid;

    private string $end;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
        Features::override(['auto_renew' => true, 'subscription' => true]);
        [$pid, $this->sku] = $this->makeProduct(['install_mode' => 'MANAGED'], ['pricing_mode' => 'SUBSCRIPTION', 'license_type' => 'SUBSCRIPTION', 'install_mode' => 'MANAGED', 'period_months' => 12, 'list_price_cents' => 120000]);
        $this->end = Clock::now()->addDays(20)->format('Y-m-d H:i:s');
        $this->lid = app(Licenses::class)->grant(['company_id' => 5, 'product_id' => $pid, 'sku_id' => $this->sku, 'type' => 'SUBSCRIPTION', 'mode' => 'MANAGED', 'source' => 'ORDER', 'source_ref' => 'ar1', 'expires_at' => $this->end]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function toggle(array $body, int $cid = 5, int $uid = 10, string $role = 'super_admin')
    {
        return $this->postJson("/api/v1/market/licenses/{$this->lid}/auto-renew", $body, $this->gw($cid, $uid, $role));
    }

    private function turnOn(): void
    {
        $this->toggle(['on' => true, 'agree' => true, 'max_cents' => 120000])->assertOk()->assertJsonPath('data.status', 'ON');
    }

    private function sweepAt(int $daysBefore, int $hours = 0): void
    {
        $this->travelTo(Clock::parse($this->end)->subDays($daysBefore)->addHours($hours));
        $this->artisan('license:sweep')->assertExitCode(0);
    }

    private function lastRun(): ?object
    {
        return DB::table('lic_auto_renew_runs')->where('license_id', $this->lid)->orderByDesc('id')->first();
    }

    private function expires(): string
    {
        return (string) DB::table('lic_licenses')->where('id', $this->lid)->value('expires_at');
    }

    private function told(string $word): int
    {
        return DB::table('mkt_notifications')->where('event', 'market.license.auto_renew')->where('role', 'SUPER_ADMIN')->where('title', 'like', "%$word%")->count();
    }

    public function test_default_off_and_never_charged_without_consent(): void
    {
        $this->getJson("/api/v1/market/licenses/{$this->lid}/auto-renew", $this->gw(5))->assertOk()->assertJsonPath('data.status', 'OFF')->assertJsonPath('data.current_max_cents', 120000);
        // 只有老列是 true、没有同意记录：不提醒、不扣
        DB::table('lic_licenses')->where('id', $this->lid)->update(['auto_renew' => true]);
        $this->sweepAt(5);
        $this->sweepAt(1);
        $this->assertNull($this->lastRun());
        $this->assertSame(0, DB::table('mkt_orders')->count());
    }

    public function test_consent_rules(): void
    {
        $this->toggle(['on' => true, 'max_cents' => 120000])->assertStatus(422);                                     // 没勾同意
        $this->toggle(['on' => true, 'agree' => true, 'max_cents' => 1])->assertStatus(409)->assertJsonPath('code', 'PRICE_CHANGED'); // 看到的价格不对
        $this->toggle(['on' => true, 'agree' => true, 'max_cents' => 120000], 5, 11, 'member')->assertStatus(403);
        $this->toggle(['on' => true, 'agree' => true, 'max_cents' => 120000], 6)->assertStatus(404);                  // 别的企业
        Features::override(['auto_renew' => false, 'subscription' => true]);
        $this->toggle(['on' => true, 'agree' => true, 'max_cents' => 120000])->assertStatus(403);
        Features::override(['auto_renew' => true, 'subscription' => true]);
        $this->turnOn();
        $c = DB::table('lic_auto_renewals')->first();
        $this->assertSame(10, (int) $c->consent_by);
        $this->assertNotNull($c->consent_at);
        // 开关关了也能关掉
        Features::override(['auto_renew' => false, 'subscription' => true]);
        $this->toggle(['on' => false])->assertOk()->assertJsonPath('data.status', 'OFF');
    }

    public function test_remind_then_charge_once(): void
    {
        $this->turnOn();
        $this->sweepAt(10);
        $this->assertNull($this->lastRun());
        $this->sweepAt(6);
        $this->assertSame('REMINDED', $this->lastRun()->status);
        $this->assertSame(1, $this->told('自动续费'));
        $this->assertSame(0, $this->autoPayCalls);
        $this->sweepAt(4);
        $this->assertSame(0, $this->autoPayCalls, '没到扣款日不扣');
        $this->sweepAt(3, 1);
        $this->assertSame('CHARGED', $this->lastRun()->status);
        $this->assertSame(1, $this->autoPayCalls);
        $this->assertSame(Clock::parse($this->end)->addMonths(12)->format('Y-m-d H:i:s'), $this->expires());
        $this->sweepAt(2);
        $this->sweepAt(1);
        $this->assertSame(1, $this->autoPayCalls, '同一期只扣一次');
        $this->assertSame(1, $this->told('已自动续费'));
    }

    /** 快到期才开：也要先提醒、满 24 小时才扣 */
    public function test_late_consent_still_gets_notice(): void
    {
        $this->travelTo(Clock::parse($this->end)->subDays(2));
        $this->turnOn();
        $this->sweepAt(2);
        $this->assertSame('REMINDED', $this->lastRun()->status);
        $this->sweepAt(2, 20);
        $this->assertSame(0, $this->autoPayCalls);
        $this->sweepAt(2, 25);
        $this->assertSame(1, $this->autoPayCalls);
    }

    public function test_turn_off_after_reminder_stops_charge(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        $this->toggle(['on' => false])->assertOk();
        $this->sweepAt(2);
        $this->assertSame('CANCELLED', $this->lastRun()->status);
        $this->assertSame(0, $this->autoPayCalls);
        $this->assertSame(0, DB::table('mkt_orders')->count());
    }

    public function test_price_rise_needs_new_consent(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        DB::table('mkt_skus')->where('id', $this->sku)->update(['list_price_cents' => 150000]);
        $this->sweepAt(2);
        $this->assertSame('PRICE_CHANGED', $this->lastRun()->status);
        $this->assertSame(0, $this->autoPayCalls);
        $this->assertSame('NEEDS_CONSENT', DB::table('lic_auto_renewals')->value('status'));
        $this->assertSame(1, $this->told('重新确认'));
        // 重新同意新价格后恢复，照样先提醒再扣
        $this->toggle(['on' => true, 'agree' => true, 'max_cents' => 150000])->assertOk();
        $this->sweepAt(2, 1);
        $this->assertSame('REMINDED', $this->lastRun()->status);
        $this->sweepAt(0, -1);
        $this->assertSame('CHARGED', $this->lastRun()->status);
        $this->assertSame(150000, (int) DB::table('mkt_orders')->value('pay_cents'));
    }

    public function test_insufficient_balance_retries_then_gives_up(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        $this->autoPayMode = 'INSUFFICIENT';
        $this->sweepAt(3, 1);
        $this->assertSame('FAILED', $this->lastRun()->status);
        $this->assertSame('CLOSED', DB::table('mkt_orders')->value('status'), '没扣成的单要关掉，不留着重复付');
        $this->assertSame(1, $this->told('没有扣款成功'));
        $this->sweepAt(3, 2);
        $this->assertSame(1, $this->autoPayCalls, '隔天才重试');
        $this->sweepAt(2, 2);
        $this->sweepAt(1, 3);
        $this->assertSame('GAVE_UP', $this->lastRun()->status);
        $this->assertSame(3, $this->autoPayCalls);
        $this->sweepAt(0, 4);
        $this->assertSame(3, $this->autoPayCalls);
        $this->assertSame($this->end, $this->expires());
    }

    public function test_topup_before_retry_succeeds(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        $this->autoPayMode = 'INSUFFICIENT';
        $this->sweepAt(3, 1);
        $this->autoPayMode = 'OK';
        $this->sweepAt(2, 2);
        $this->assertSame('CHARGED', $this->lastRun()->status);
        $this->assertSame(2, (int) $this->lastRun()->attempts);
    }

    /** 扣了钱但应答丢了：按 billing 实际状态认，不再扣第二次 */
    public function test_lost_response_is_not_charged_twice(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        $this->autoPayMode = 'TIMEOUT';
        $this->sweepAt(3, 1);
        $this->assertSame('CHARGED', $this->lastRun()->status);
        $this->sweepAt(2, 2);
        $this->assertSame(1, $this->autoPayCalls);
        $this->assertSame(1, DB::table('mkt_orders')->count());
        $this->assertSame(Clock::parse($this->end)->addMonths(12)->format('Y-m-d H:i:s'), $this->expires());
    }

    /** 上一轮中断在 CHARGING：先核对订单，已付就收尾，不再扣；开关关了也要核对完 */
    public function test_interrupted_run_is_reconciled(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        $this->sweepAt(3, 1);
        DB::table('lic_auto_renew_runs')->update(['status' => 'CHARGING']);
        Features::override(['auto_renew' => false, 'subscription' => true]);
        $this->sweepAt(3, 2);
        $this->assertSame('CHARGED', $this->lastRun()->status);
        $this->assertSame(1, $this->autoPayCalls);
    }

    /** 提醒后客户自己手动续了：跳过，不再扣 */
    public function test_manual_renewal_skips(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        $q = $this->postJson("/api/v1/market/licenses/{$this->lid}/renew", [], $this->gw(5))->assertOk()->json('data');
        $no = $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw(5))->assertOk()->json('data.order_no');
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'status' => 'PAID', 'event_key' => 'm'])->assertOk();
        $this->sweepAt(2);
        $this->assertSame('SKIPPED', $this->lastRun()->status);
        $this->assertSame(0, $this->autoPayCalls);
    }

    /** billing 不让关单、订单仍可付：不算失败、不再建单、不再扣；关得掉以后才进重试 */
    public function test_refused_close_keeps_order_and_blocks_second_charge(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        $this->autoPayMode = 'INSUFFICIENT';
        $this->closeRefused = ['*'];
        $this->sweepAt(3, 1);
        $this->assertSame('CHARGING', $this->lastRun()->status);
        $this->assertNotNull($this->lastRun()->order_no);
        $this->assertSame('PENDING_PAY', DB::table('mkt_orders')->value('status'));
        $this->assertSame(1, $this->told('还在确认'));
        $this->assertSame(0, $this->told('没有扣款成功'));
        $this->autoPayMode = 'OK';
        $this->sweepAt(2, 2);
        $this->sweepAt(2, 3);
        $this->assertSame(1, $this->autoPayCalls, '上一张单没结果之前不能再扣');
        $this->assertSame(1, DB::table('mkt_orders')->count());
        $this->assertSame(1, $this->told('还在确认'), '只通知一次');
        $this->closeRefused = [];
        $this->sweepAt(2, 4);
        $this->assertSame('FAILED', $this->lastRun()->status);
        $this->assertSame('CLOSED', DB::table('mkt_orders')->value('status'));
        $this->sweepAt(1, 5);
        $this->assertSame('CHARGED', $this->lastRun()->status);
        $this->assertSame(2, $this->autoPayCalls);
    }

    /** 关不掉的那张单后来付成了：按已续费收尾，只续一期 */
    public function test_refused_close_then_paid_is_settled(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        $this->autoPayMode = 'INSUFFICIENT';
        $this->closeRefused = ['*'];
        $this->sweepAt(3, 1);
        $this->billingPaid((string) DB::table('mkt_orders')->value('order_no'));
        $this->sweepAt(3, 2);
        $this->assertSame('CHARGED', $this->lastRun()->status);
        $this->assertNull($this->lastRun()->last_error);
        $this->assertSame(1, DB::table('mkt_orders')->count());
        $this->assertSame(Clock::parse($this->end)->addMonths(12)->format('Y-m-d H:i:s'), $this->expires());
    }

    /** 等结果期间客户关掉自动续费：关单成功后停掉，不再重试 */
    public function test_turn_off_while_waiting(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        $this->autoPayMode = 'INSUFFICIENT';
        $this->closeRefused = ['*'];
        $this->sweepAt(3, 1);
        $this->toggle(['on' => false])->assertOk();
        $this->assertSame('CHARGING', $this->lastRun()->status);
        $this->closeRefused = [];
        $this->sweepAt(3, 2);
        $this->assertSame('CANCELLED', $this->lastRun()->status);
        $this->sweepAt(1);
        $this->assertSame(1, $this->autoPayCalls);
    }

    /** 建单应答丢了：billing 那边其实有单，要先把它也关掉，不能只关本地 */
    public function test_lost_create_response_closes_billing_order_too(): void
    {
        $this->turnOn();
        $this->sweepAt(6);
        $this->createLost = 1;
        $this->sweepAt(3, 1);
        $this->assertSame('FAILED', $this->lastRun()->status);
        $this->assertSame(['CLOSED'], array_values(array_column($this->billingOrders, 'status')));
        $this->assertSame(0, $this->autoPayCalls);
    }

    /** 一张单关不掉，不影响同一轮里别家的扣款 */
    public function test_one_stuck_order_does_not_block_others(): void
    {
        $pid = (int) DB::table('lic_licenses')->where('id', $this->lid)->value('product_id');
        $other = app(Licenses::class)->grant(['company_id' => 6, 'product_id' => $pid, 'sku_id' => $this->sku, 'type' => 'SUBSCRIPTION', 'mode' => 'MANAGED', 'source' => 'ORDER', 'source_ref' => 'ar2',
            'expires_at' => Clock::parse($this->end)->addDay()->format('Y-m-d H:i:s')]);
        $this->turnOn();
        $this->postJson("/api/v1/market/licenses/{$other}/auto-renew", ['on' => true, 'agree' => true, 'max_cents' => 120000], $this->gw(6))->assertOk();
        $this->sweepAt(6);
        $this->sweepAt(5);
        $this->autoPayMode = 'INSUFFICIENT';
        $this->closeRefused = ['*'];
        $this->sweepAt(3, 1);
        $this->autoPayMode = 'OK';
        $this->sweepAt(2, 1);
        $st = DB::table('lic_auto_renew_runs')->pluck('status', 'license_id');
        $this->assertSame('CHARGING', $st[$this->lid]);
        $this->assertSame('CHARGED', $st[$other]);
    }
}
