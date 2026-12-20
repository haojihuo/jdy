<?php

namespace Tests\Modules\Promotion;

use App\Modules\Core\Services\Features;
use App\Modules\Promotion\Services\Promotions;
use Database\Seeders\PromotionSeeder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Service\Ms2Fakes;
use Tests\TestCase;

/** 推广支付单建单报错 / 应答丢了（product/fix-handoff/M1 §12）：只查不建；问不清楚不取消；迟到的单关掉；取消后才付的款按档期恢复或原路退 */
class PromotionLostBillTest extends TestCase
{
    use Ms2Fakes;

    private ?\Closure $onCreate = null;

    private ?\Closure $onLookup = null;

    private bool $refundDown = false;

    private int $pid = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->intercept = function ($r) {
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/billing/market/orders')) {
                return $this->onCreate !== null ? ($this->onCreate)($r) : null;
            }
            if ($this->refundDown && str_ends_with($r->url(), '/refunds')) {
                return Http::response('', 502);
            }

            return $r->method() === 'GET' && preg_match('#/billing/market/orders/MP\w+$#', $r->url()) && $this->onLookup !== null ? ($this->onLookup)($r) : null;
        };
        $this->fakeMs2();
        $this->seed(PromotionSeeder::class);
        Features::override(['paid_promotion' => true]);
        $this->seller(7);
        DB::table('mkm_slots')->where('code', 'search_top')->update(['capacity' => 1]);
        [$this->pid] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();
        parent::tearDown();
    }

    private function apply(?int $pid = null)
    {
        return $this->postJson('/api/v1/market/partner/promotions', ['product_id' => $pid ?? $this->pid, 'slot_id' => (int) DB::table('mkm_slots')->where('code', 'search_top')->value('id'),
            'start_date' => now()->addDays(2)->format('Y-m-d'), 'days' => 3], $this->gw(70));
    }

    /** billing 没收到建单请求，也明确说没有 → 活动已取消 */
    private function cancelledWithoutBill(): string
    {
        $this->onCreate = fn () => Http::response('', 502);
        $this->apply()->assertStatus(503);
        $this->onCreate = null;
        $c = DB::table('mkm_campaigns')->orderByDesc('id')->first();
        $this->assertSame(['CANCELLED', null], [$c->status, $c->billing_order_no]);

        return (string) $c->campaign_no;
    }

    /** 建单请求迟到：现在才在 billing 建成 */
    private function arrive(string $no, array $extra = []): void
    {
        $bo = 'BO'.substr($no, 2);
        $this->billingOrders[$bo] = $extra + ['order_no' => $bo, 'ref_id' => $no, 'company_id' => 70, 'amount_cents' => 15000, 'status' => 'PENDING'];
    }

    private function paidCallback(string $no)
    {
        return $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET_PROMO', 'status' => 'PAID', 'event_key' => $no.':PAID']);
    }

    private function row(string $no): object
    {
        return DB::table('mkm_campaigns')->where('campaign_no', $no)->first();
    }

    private function sweep(): void
    {
        $this->artisan('market:promotion-sweep')->assertExitCode(0);
    }

    private function refunds(string $no): array
    {
        return array_column($this->billingRefunds['BO'.substr($no, 2)] ?? [], 'amount_cents');
    }

    /** 应答丢了但单建好了：当场查回来，伙伴无感 */
    public function test_lost_response_is_recovered_at_once(): void
    {
        $this->createLost = 1;
        $d = $this->apply()->assertOk()->json('data');
        $this->assertSame('PENDING_PAY', $d['campaign']['status']);
        $this->assertSame('BO'.substr($d['campaign']['campaign_no'], 2), $d['billing_order_no']);
        $this->assertSame($d['billing_order_no'], $this->row($d['campaign']['campaign_no'])->billing_order_no);
    }

    /** 明确没有：取消并释放推广位，别人能买 */
    public function test_definitely_missing_releases_slot(): void
    {
        $this->cancelledWithoutBill();
        $this->apply()->assertOk();
    }

    /** 问不清楚：保留待付款、继续占位，伙伴取消也不放行；能查到以后补回单号 */
    public function test_unclear_keeps_campaign_then_recovers(): void
    {
        $this->createLost = 1;
        $this->onLookup = fn () => throw new ConnectionException('timeout');
        $this->apply()->assertStatus(503);
        $no = (string) DB::table('mkm_campaigns')->value('campaign_no');
        $this->apply()->assertStatus(409); // 推广位还占着
        $this->travel(40)->minutes();
        foreach ([fn () => Http::response('', 502), fn () => Http::response('<html>', 404), fn () => Http::response(['code' => 'OK', 'data' => []])] as $i => $answer) {
            $this->onLookup = $answer;
            $this->sweep();
            $this->assertGreaterThanOrEqual(400, $this->postJson("/api/v1/market/partner/promotions/$no/cancel", [], $this->gw(70))->status());
            $this->assertSame('PENDING_PAY', $this->row($no)->status, "第 {$i} 种");
        }
        $this->onLookup = null;
        $this->sweep();
        $this->assertSame('BO'.substr($no, 2), $this->row($no)->billing_order_no);
        $this->assertSame('CLOSED', $this->billingOrders['BO'.substr($no, 2)]['status']); // 已过 30 分钟，按超时关
        $this->assertSame('CANCELLED', $this->row($no)->status);
    }

    /** 问不清楚之后查明没有：刚建的先等 2 分钟（可能正在建单），之后取消 */
    public function test_sweep_waits_for_create_in_flight(): void
    {
        $this->onCreate = fn () => Http::response('', 502);
        $this->onLookup = fn () => Http::response('', 502);
        $this->apply()->assertStatus(503);
        $no = (string) DB::table('mkm_campaigns')->value('campaign_no');
        $this->onLookup = null;
        $this->sweep();
        $this->assertSame('PENDING_PAY', $this->row($no)->status);
        $this->travel(3)->minutes();
        $this->sweep();
        $this->assertSame('CANCELLED', $this->row($no)->status);
    }

    /** 取消后迟到建成的单：关掉，关不掉下一轮再关 */
    public function test_late_bill_is_closed(): void
    {
        $no = $this->cancelledWithoutBill();
        $this->sweep();
        $this->arrive($no);
        $this->closeRefused = ['*'];
        $this->sweep();
        $this->assertNull($this->row($no)->billing_order_no);
        $this->closeRefused = [];
        $this->sweep();
        $this->assertSame(['CANCELLED', 'BO'.substr($no, 2), 'CLOSED'], [$this->row($no)->status, $this->row($no)->billing_order_no, $this->billingOrders['BO'.substr($no, 2)]['status']]);
    }

    /** 取消后才付款、档期还空着：恢复待审核，不退款；重复通知不重复处理 */
    public function test_late_payment_restores_when_slot_free(): void
    {
        $no = $this->cancelledWithoutBill();
        $this->arrive($no);
        $this->billingPaid($no);
        $this->paidCallback($no)->assertOk();
        $this->paidCallback($no)->assertOk();
        $this->sweep();
        $c = $this->row($no);
        $this->assertSame(['IN_REVIEW', 'BO'.substr($no, 2)], [$c->status, $c->billing_order_no]);
        $this->assertNotNull($c->paid_at);
        $this->assertSame([], $this->refunds($no));
        $this->apply()->assertStatus(409); // 重新占住了
    }

    /** 取消后才付款、位置已被别人占：不恢复，原路退一次 */
    public function test_late_payment_refunds_when_slot_taken(): void
    {
        $no = $this->cancelledWithoutBill();
        [$other] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70]);
        $taken = $this->apply($other)->assertOk()->json('data.campaign.campaign_no');
        $this->arrive($no);
        $this->billingPaid($no);
        $this->paidCallback($no)->assertOk();
        $this->paidCallback($no)->assertOk();
        $this->travel(10)->minutes();
        $this->sweep();
        $this->assertSame(['CANCELLED', 15000], [$this->row($no)->status, (int) $this->row($no)->refund_cents]);
        $this->assertSame([15000], $this->refunds($no));
        $this->assertSame([], $this->refunds($taken)); // 占位的那个不受影响
    }

    /** 付款时投放日期已经到了：退款；退款没提交成功，定时任务接着退，只退一次 */
    public function test_refund_is_retried_when_dates_passed(): void
    {
        $no = $this->cancelledWithoutBill();
        $this->arrive($no);
        $this->billingPaid($no);
        $this->travel(3)->days();
        $this->refundDown = true;
        $this->assertGreaterThanOrEqual(500, $this->paidCallback($no)->status());
        $this->assertSame(['CANCELLED', 0], [$this->row($no)->status, (int) $this->row($no)->refund_cents]);
        $this->assertNotNull($this->row($no)->paid_at);
        $this->refundDown = false;
        $this->travel(6)->minutes();
        $this->sweep();
        $this->travel(6)->minutes();
        $this->sweep();
        $this->assertSame([15000], $this->refunds($no));
        $this->assertSame(15000, (int) $this->row($no)->refund_cents);
    }

    /** 建单途中活动被取消：应答回来后把新单关掉 */
    public function test_cancelled_while_creating(): void
    {
        $this->onCreate = function () {
            $svc = app(Promotions::class);
            $svc->cancel($svc->byNo((string) DB::table('mkm_campaigns')->value('campaign_no')));

            return null;
        };
        $this->apply()->assertStatus(409)->assertJsonPath('data.state', 'CANCELLED');
        $no = (string) DB::table('mkm_campaigns')->value('campaign_no');
        $this->assertSame(['CANCELLED', 'CLOSED'], [$this->row($no)->status, $this->billingOrders['BO'.substr($no, 2)]['status']]);
    }

    /** 查到的单金额对不上：不认、不取消 */
    public function test_mismatched_bill_is_not_adopted(): void
    {
        $this->onCreate = function ($r) {
            $this->arrive($r['market_order_no'], ['amount_cents' => 1]);

            return Http::response('', 502);
        };
        $this->apply()->assertStatus(503);
        $c = DB::table('mkm_campaigns')->first();
        $this->assertSame(['PENDING_PAY', null], [$c->status, $c->billing_order_no]);
    }
}
