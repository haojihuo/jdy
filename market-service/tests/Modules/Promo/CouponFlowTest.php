<?php

namespace Tests\Modules\Promo;

use App\Modules\Core\Services\Features;
use App\Modules\Trade\Services\Orders;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Trade\BillingFake;
use Tests\TestCase;

/** C4 · 优惠券 / 满减：和真实 billing 的金额口径、叠加上限、过期、领取时间与预算、退款归还、规则校验 */
class CouponFlowTest extends TestCase
{
    use BillingFake;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakeServices();
        Features::override(['coupon' => true]);
    }

    private function campaign(array $rules, array $row = []): int
    {
        return (int) DB::table('mkc_campaigns')->insertGetId($row + ['code' => 'C'.bin2hex(random_bytes(4)), 'kind' => 'COUPON', 'name' => '券', 'bearer' => 'PLATFORM', 'status' => 'ACTIVE',
            'rules' => json_encode($rules), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function claim(int $cid, int $campaign): string
    {
        return $this->postJson("/api/v1/market/coupons/campaigns/{$campaign}/claim", [], $this->gw($cid))->assertOk()->json('data.coupon_no');
    }

    private function buyWith(int $cid, array $items, array $coupons): string
    {
        $q = $this->postJson('/api/v1/market/checkout', ['items' => $items, 'coupon_nos' => $coupons], $this->gw($cid))->assertOk()->json('data');

        return $this->postJson('/api/v1/market/orders', ['submit_token' => $q['submit_token']], $this->gw($cid))->assertOk()->json('data.order_no');
    }

    private function pay(string $no): void
    {
        $this->billingPaid($no);
        $this->billingCallback(['order_no' => 'BO'.substr($no, 2), 'market_order_no' => $no, 'type' => 'MARKET', 'status' => 'PAID', 'event_key' => $no.':PAID'])->assertOk();
    }

    /** 下单金额和行明细要对得上，否则真实 billing 回 LINES_MISMATCH，用券的单一张都建不出来 */
    public function test_order_with_coupon_reaches_billing(): void
    {
        [, $a] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70], ['list_price_cents' => 10000]);
        [, $b] = $this->makeProduct([], ['list_price_cents' => 3333]);
        $c = $this->claim(5, $this->campaign(['type' => 'AMOUNT', 'value' => 1000]));
        $no = $this->buyWith(5, [['sku_id' => $a], ['sku_id' => $b]], [$c]);
        $this->assertSame(12333, (int) DB::table('mkt_orders')->where('order_no', $no)->value('pay_cents'));
        $this->assertSame('LOCKED', DB::table('mkc_coupons')->where('coupon_no', $c)->value('status'));
        $this->pay($no);
        $this->pay($no); // 重复回调
        $this->assertSame('USED', DB::table('mkc_coupons')->where('coupon_no', $c)->value('status'));
        $this->assertSame(1000, (int) DB::table('mkc_campaigns')->value('used_cents'));
    }

    /** 整单退款：没过期的券还给企业、活动已用金额减回去；部分退款不还；重复的退款回调不重复还 */
    public function test_full_refund_returns_coupon_once_partial_does_not(): void
    {
        [, $a] = $this->makeProduct([], ['list_price_cents' => 10000]);
        [, $b] = $this->makeProduct([], ['list_price_cents' => 10000]);
        $camp = $this->campaign(['type' => 'AMOUNT', 'value' => 2000]);
        $c = $this->claim(5, $camp);
        $no = $this->buyWith(5, [['sku_id' => $a], ['sku_id' => $b]], [$c]);
        $this->pay($no);
        $orders = app(Orders::class);
        $o = fn () => DB::table('mkt_orders')->where('order_no', $no)->first();
        $orders->refund($o(), [['line_no' => 1]], '退', 'rk1', 'AFTERSALE', null, 900, 'PLATFORM', 901);
        $this->assertSame('USED', DB::table('mkc_coupons')->where('coupon_no', $c)->value('status'), '部分退款不还券');
        $orders->refund($o(), [['line_no' => 2]], '退', 'rk2', 'AFTERSALE', null, 900, 'PLATFORM', 901);
        $row = DB::table('mkc_coupons')->where('coupon_no', $c)->first();
        $this->assertSame('UNUSED', $row->status);
        $this->assertNull($row->order_no);
        $this->assertSame(0, (int) DB::table('mkc_campaigns')->where('id', $camp)->value('used_cents'));
        app(\App\Modules\Promo\Services\PromoEngine::class)->giveBack($no);
        $this->assertSame(0, (int) DB::table('mkc_campaigns')->where('id', $camp)->value('used_cents'));
        // 还回来的券能再用一次
        [, $d] = $this->makeProduct([], ['list_price_cents' => 10000]);
        $this->buyWith(5, [['sku_id' => $d]], [$c]);
    }

    public function test_refund_after_coupon_expired_marks_expired(): void
    {
        [, $a] = $this->makeProduct([], ['list_price_cents' => 10000]);
        $c = $this->claim(5, $this->campaign(['type' => 'AMOUNT', 'value' => 2000, 'valid_days' => 3]));
        $no = $this->buyWith(5, [['sku_id' => $a]], [$c]);
        $this->pay($no);
        $this->travel(4)->days();
        app(Orders::class)->refund(DB::table('mkt_orders')->where('order_no', $no)->first(), [['line_no' => 1]], '退', 'rk1', 'AFTERSALE', null, 900, 'PLATFORM', 901);
        $this->assertSame('EXPIRED', DB::table('mkc_coupons')->where('coupon_no', $c)->value('status'));
        $this->travelBack();
    }

    /** 没到开始时间：看不到也领不了；企业端不返回预算和已用金额 */
    public function test_not_started_campaign_is_hidden_and_budget_not_leaked(): void
    {
        $id = $this->campaign(['type' => 'AMOUNT', 'value' => 100], ['starts_at' => now()->addDay(), 'budget_cents' => 99900]);
        $this->getJson('/api/v1/market/coupons/available', $this->gw(5))->assertOk()->assertJsonCount(0, 'data.items');
        $this->postJson("/api/v1/market/coupons/campaigns/{$id}/claim", [], $this->gw(5))->assertStatus(409);
        DB::table('mkc_campaigns')->update(['starts_at' => null]);
        $item = $this->getJson('/api/v1/market/coupons/available', $this->gw(5))->assertOk()->assertJsonCount(1, 'data.items')->json('data.items.0');
        $this->assertArrayNotHasKey('budget_cents', $item);
        $this->assertArrayNotHasKey('used_cents', $item);
    }

    /** 预算：按「已用 + 已锁 + 已领未用的最大面额」算，超了就不再发 */
    public function test_budget_stops_claiming(): void
    {
        $id = $this->campaign(['type' => 'AMOUNT', 'value' => 1000, 'per_company_limit' => 5], ['budget_cents' => 2500]);
        $this->claim(5, $id);
        $this->claim(5, $id);
        $this->postJson("/api/v1/market/coupons/campaigns/{$id}/claim", [], $this->gw(5))->assertStatus(409)->assertJsonPath('data.state', 'BUDGET_USED_UP');
    }

    /** 活动正常结束：已领的券到自己的有效期前还能用（后台页面就是这么写的）；取消的活动不能用 */
    public function test_claimed_coupon_survives_campaign_end_but_not_cancel(): void
    {
        [, $a] = $this->makeProduct([], ['list_price_cents' => 10000]);
        $id = $this->campaign(['type' => 'AMOUNT', 'value' => 1000, 'valid_days' => 30], ['ends_at' => now()->addDay()]);
        $c = $this->claim(5, $id);
        $this->travel(2)->days();
        $this->artisan('market:promo-sweep')->assertExitCode(0);
        $this->assertSame('ENDED', DB::table('mkc_campaigns')->where('id', $id)->value('status'));
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $a]], 'coupon_nos' => [$c]], $this->gw(5))->assertOk()->assertJsonPath('data.totals.pay_cents', 9000);
        DB::table('mkc_campaigns')->where('id', $id)->update(['status' => 'CANCELLED']);
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $a]], 'coupon_nos' => [$c]], $this->gw(5))->assertStatus(422);
        $this->travelBack();
    }

    /** 过期、别人的、同出资方两张、没到门槛都不行 */
    public function test_expired_foreign_stacked_and_threshold_rejected(): void
    {
        [, $a] = $this->makeProduct([], ['list_price_cents' => 10000]);
        $c1 = $this->claim(5, $this->campaign(['type' => 'AMOUNT', 'value' => 100]));
        $c2 = $this->claim(5, $this->campaign(['type' => 'AMOUNT', 'value' => 100]));
        $c3 = $this->claim(5, $this->campaign(['type' => 'AMOUNT', 'value' => 100, 'threshold_cents' => 10001]));
        $chk = fn (array $nos, int $cid = 5) => $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $a]], 'coupon_nos' => $nos], $this->gw($cid));
        $chk([$c1, $c2])->assertStatus(422);
        $chk([$c3])->assertStatus(422);
        $chk([$c1], 6)->assertStatus(422);
        DB::table('mkc_coupons')->where('coupon_no', $c1)->update(['valid_to' => now()->subMinute()]);
        $chk([$c1])->assertStatus(422);
    }

    /** 多个满减活动：一件商品只享受最划算的一个，不叠加 */
    public function test_full_reductions_do_not_stack_on_same_line(): void
    {
        [, $a] = $this->makeProduct([], ['list_price_cents' => 10000]);
        $this->campaign(['tiers' => [['threshold_cents' => 5000, 'off_cents' => 1000]]], ['kind' => 'FULL_REDUCTION']);
        $this->campaign(['tiers' => [['threshold_cents' => 5000, 'off_cents' => 3000]]], ['kind' => 'FULL_REDUCTION']);
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $a]]], $this->gw(5))->assertOk()->assertJsonPath('data.totals.pay_cents', 7000);
    }

    /** 券抵到 0 元：billing 不建 0 元单，伙伴结算会找不到单，所以至少留 1 分钱 */
    public function test_coupon_leaves_at_least_one_cent(): void
    {
        [, $a] = $this->makeProduct(['owner_partner_id' => 7, 'owner_company_id' => 70], ['list_price_cents' => 5000]);
        $c = $this->claim(5, $this->campaign(['type' => 'AMOUNT', 'value' => 9900]));
        $this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $a]], 'coupon_nos' => [$c]], $this->gw(5))->assertOk()->assertJsonPath('data.totals.pay_cents', 1);
    }

    /** 确认单给出每张券能不能用、能减多少，页面不用自己猜 */
    public function test_checkout_lists_coupon_options(): void
    {
        [, $a] = $this->makeProduct([], ['list_price_cents' => 10000]);
        $ok = $this->claim(5, $this->campaign(['type' => 'PERCENT', 'value' => 10, 'max_off_cents' => 600]));
        $no = $this->claim(5, $this->campaign(['type' => 'AMOUNT', 'value' => 100, 'threshold_cents' => 20000]));
        $opts = collect($this->postJson('/api/v1/market/checkout', ['items' => [['sku_id' => $a]]], $this->gw(5))->assertOk()->json('data.coupon_options'))->keyBy('coupon_no');
        $this->assertTrue($opts[$ok]['usable']);
        $this->assertSame(600, $opts[$ok]['off_cents']);
        $this->assertFalse($opts[$no]['usable']);
        $this->assertNotEmpty($opts[$no]['reason']);
    }

    /** 后台规则校验：比例 1–100、金额 > 0、预算下的比例券要封顶、满减档位要合理 */
    public function test_admin_rules_are_validated(): void
    {
        $post = fn (string $kind, array $rules, array $x = []) => $this->postJson('/api/v1/market/admin/promo/campaigns', ['kind' => $kind, 'name' => '活动', 'rules' => $rules] + $x, $this->admin());
        $post('COUPON', ['type' => 'PERCENT', 'value' => 5000])->assertStatus(422);
        $post('COUPON', ['type' => 'AMOUNT', 'value' => 0])->assertStatus(422);
        $post('COUPON', ['type' => 'AMOUNT', 'value' => -5])->assertStatus(422);
        $post('COUPON', ['type' => 'WHAT', 'value' => 5])->assertStatus(422);
        $post('COUPON', ['type' => 'PERCENT', 'value' => 10], ['budget_cents' => 1000])->assertStatus(422);
        $post('COUPON', ['type' => 'PERCENT', 'value' => 10, 'max_off_cents' => 100], ['budget_cents' => 1000])->assertOk();
        $post('COUPON', [])->assertStatus(422);
        $post('FULL_REDUCTION', ['tiers' => []])->assertStatus(422);
        $post('FULL_REDUCTION', ['tiers' => [['threshold_cents' => 100, 'off_cents' => 200]]])->assertStatus(422);
        $id = $post('FULL_REDUCTION', ['tiers' => [['threshold_cents' => 1000, 'off_cents' => 200]]])->assertOk()->json('data.id');
        $this->putJson("/api/v1/market/admin/promo/campaigns/{$id}", ['rules' => ['tiers' => []]], $this->admin())->assertStatus(422);
        // 老草稿规则不对：启用时再拦一次
        $bad = $this->campaign(['type' => 'AMOUNT', 'value' => 0], ['status' => 'DRAFT']);
        $this->postJson("/api/v1/market/admin/promo/campaigns/{$bad}/activate", [], $this->admin())->assertStatus(422);
    }

    /** billing 不让关单、订单仍可付：取消和超时都不退券，客户看到清楚的提示；关成了才退 */
    public function test_coupon_stays_locked_when_close_is_refused(): void
    {
        [, $a] = $this->makeProduct([], ['list_price_cents' => 10000]);
        $c = $this->claim(5, $this->campaign(['type' => 'AMOUNT', 'value' => 1000]));
        $no = $this->buyWith(5, [['sku_id' => $a]], [$c]);
        $other = $this->buyWith(6, [['sku_id' => $a]], []);
        $row = fn () => [DB::table('mkt_orders')->where('order_no', $no)->value('status'), DB::table('mkc_coupons')->where('coupon_no', $c)->value('status'), DB::table('mkc_usages')->where('order_no', $no)->value('status')];
        $this->closeRefused = ['BO'.substr($no, 2)];
        $msg = $this->postJson("/api/v1/market/orders/{$no}/cancel", [], $this->gw(5))->assertStatus(409)->json('message');
        $this->assertStringContainsString('还没有取消', $msg);
        $this->assertSame(['PENDING_PAY', 'LOCKED', 'LOCKED'], $row());
        // 超时任务：这张关不掉，同一轮里别的单照常关
        $this->travel(31)->minutes();
        $this->artisan('market:trade-sweep')->assertExitCode(0);
        $this->assertSame(['PENDING_PAY', 'LOCKED', 'LOCKED'], $row());
        $this->assertSame('CLOSED', DB::table('mkt_orders')->where('order_no', $other)->value('status'));
        $this->closeRefused = [];
        $this->artisan('market:trade-sweep')->assertExitCode(0);
        $this->assertSame(['CLOSED', 'UNUSED', 'RELEASED'], $row());
        $this->travelBack();
    }
}
