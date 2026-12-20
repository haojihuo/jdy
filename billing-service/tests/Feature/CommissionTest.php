<?php

namespace Tests\Feature;

use App\Billing\Commission\CommissionService;
use App\Billing\Commission\CommissionStatementService;
use App\Billing\Reconciler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 服务商体系 V2 · N2 推广佣金（product/20 V1–V3、§1 第 3、4 条）：
 * 七种收入类型、等级比例快照（规则改版不影响已计提）、幂等、无归属 / 孤儿不计提、赠送金不计入、冷静期、
 * 退款冲销（冷静期内）/ 追偿（已结算，下期抵扣不够记欠款）、月度账单、双审入「推广收益」钱包、partner 不通重试、开关；
 * 分成规则修改双审（自审被拒、拒绝不生效、待审期间计提用旧版本）、比例上限、等级单调。
 */
class CommissionTest extends TestCase
{
    use MarketHelpers;

    /** @var array<int, array<string, mixed>> 付款企业 → partner 的归属回答 */
    private array $attr = [];

    private bool $partnerDown = false;

    private int $calls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00:00', 'Asia/Shanghai'));
        config(['billing.partner.service_url' => 'http://partner.test', 'billing.partner.internal_token' => 'pt']);
        Http::fake([
            'partner.test/api/v1/internal/partner/commission/attribution*' => function ($req) {
                $this->calls++;
                if ($this->partnerDown) {
                    return Http::response(['code' => 'UPSTREAM_UNAVAILABLE'], 503);
                }
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
                $cid = (int) ($q['company_id'] ?? 0);

                return Http::response(['code' => 'OK', 'data' => $this->attr[$cid] ?? ['attributed' => false, 'reason' => 'no_binding']]);
            },
            '*' => Http::response(['code' => 'OK']),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bind(int $cid, string $tier = 'BASIC', int $subject = 501, ?int $partnerCompany = 7): void
    {
        $this->attr[$cid] = ['attributed' => true, 'subject_id' => $subject, 'partner_company_id' => $partnerCompany, 'binding_id' => 90 + $cid,
            'tier' => ['code' => $tier, 'first_rate_bp' => 1, 'renew_rate_bp' => 1, 'app_rate_bp' => 1, 'source' => 'n1']];
    }

    private function buy(int $cid, string $type, string $sku, bool $useGift = false): string
    {
        $q = $this->postJson('/api/v1/billing/quote', ['type' => $type, 'sku_code' => $sku], $this->gw($cid))->assertOk()->json('data.quote_id');
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q], $this->gw($cid))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => $useGift], $this->gw($cid))->assertOk()->assertJsonPath('data.status', 'PAID');

        return $no;
    }

    private function item(string $orderNo, ?int $line = null): ?object
    {
        return DB::table('commission_items')->where('order_no', $orderNo)->where('item_type', 'ACCRUAL')
            ->when($line !== null, fn ($q) => $q->where('line_no', $line))->first();
    }

    private function src(string $orderNo): ?object
    {
        return DB::table('commission_sources')->where('order_no', $orderNo)->first();
    }

    private function goTo(string $at): void
    {
        Carbon::setTestNow(Carbon::parse($at, 'Asia/Shanghai'));
    }

    private function refundOrder(int $cid, string $no, int $amount): void
    {
        $id = $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => $cid, 'amount_cents' => $amount, 'reason' => '退款', 'order_no' => $no], $this->admin(900))
            ->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/refunds/{$id}/approve", [], $this->admin(901))->assertOk();
    }

    private function wallet(int $cid): int
    {
        return (int) DB::table('typed_wallets')->where('company_id', $cid)->where('wallet_code', 'PROMO_EARNINGS')->value('available_cents');
    }

    // ---------------- 收入类型 × 等级 ----------------

    public function test_first_purchase_renew_upgrade_and_tier_snapshot(): void
    {
        $this->bind(5, 'GROWTH');
        $this->fund(5, 5_000_000);
        $first = $this->buy(5, 'NEW', 'BASIC_YEAR');
        $i = $this->item($first);
        $this->assertSame(['FIRST_PURCHASE', 'GROWTH', 2500, 399000, 99750, 'PENDING', 1, 501, 7],
            [$i->revenue_type, $i->tier_code, (int) $i->rate_bp, (int) $i->base_cents, (int) $i->amount_cents, $i->status, (int) $i->rule_version, (int) $i->subject_id, (int) $i->partner_company_id]);
        $this->assertSame('2026-11-25', Carbon::parse($i->cooling_ends_at)->toDateString());

        // 规则改版：之后的付款按新版本，已计提的不动
        $rules = $this->getJson('/api/v1/billing/admin/commission/rules', $this->admin())->assertOk()->assertJsonPath('data.required_approvals', 1)->json('data.rules');
        foreach ($rules as &$r) {
            if ($r['revenue_type'] === 'RENEWAL' && $r['tier_code'] === 'CORE') {
                $r['rate_bp'] = 2200;
            }
        }
        unset($r);
        $cid = $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $rules, 'note' => '核心续费 22%', 'base_version' => 1], $this->admin(900))
            ->assertOk()->assertJsonPath('data.status', 'PENDING')->json('data.id');
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$cid}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.result_version', 2);
        $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $rules, 'base_version' => 1], $this->admin())->assertStatus(409)->assertJsonPath('code', 'STALE_VERSION');
        $this->assertSame(99750, (int) $this->item($first)->amount_cents);

        // 等级升到 CORE：续费按 v2 的 22%
        $this->bind(5, 'CORE');
        $renew = $this->buy(5, 'RENEW', 'BASIC_YEAR');
        $i = $this->item($renew);
        $this->assertSame(['RENEWAL', 'CORE', 2200, 2, 87780], [$i->revenue_type, $i->tier_code, (int) $i->rate_bp, (int) $i->rule_version, (int) $i->amount_cents]);

        // 升级：只按新增支付（订单应付 = 差价）取首购比例
        $this->bind(5, 'STRATEGIC');
        $up = $this->buy(5, 'UPGRADE', 'PRO_YEAR');
        $o = DB::table('orders')->where('order_no', $up)->first();
        $i = $this->item($up);
        $this->assertSame('UPGRADE', $i->revenue_type);
        $this->assertSame((int) $o->paid_cash_cents, (int) $i->base_cents);
        $this->assertLessThan((int) $o->list_cents, (int) $i->base_cents + 1);
        $this->assertSame(4000, (int) $i->rate_bp);
        $this->assertSame(CommissionService::bp((int) $o->paid_cash_cents, 4000), (int) $i->amount_cents);
    }

    public function test_basic_tier_and_repurchase_after_lapse_is_renewal(): void
    {
        $this->bind(6, 'BASIC');
        $this->fund(6, 2_000_000);
        $a = $this->buy(6, 'NEW', 'BASIC_MONTH');
        $this->assertSame(['FIRST_PURCHASE', 1500, 5985], [$this->item($a)->revenue_type, (int) $this->item($a)->rate_bp, (int) $this->item($a)->amount_cents]);
        // 到期回落后重新买 NEW：以前付过 → 续费比例
        $this->goTo('2027-02-01 10:00:00');
        app(\App\Billing\SubscriptionService::class)->assign(6, 'FREE', null, 'MONTH', 0, 'test');
        $b = $this->buy(6, 'NEW', 'BASIC_MONTH');
        $this->assertSame(['RENEWAL', 1000], [$this->item($b)->revenue_type, (int) $this->item($b)->rate_bp]);
    }

    public function test_tier_code_in_plan_form_maps_to_rule_table(): void
    {
        // N1 等级代码若带套餐前缀（PT_CORE），按规则表 CORE 取比例并快照成 CORE
        $this->bind(8, 'PT_CORE');
        $this->fund(8, 2_000_000);
        $a = $this->buy(8, 'NEW', 'BASIC_MONTH');
        $this->assertSame(['CORE', 3500], [$this->item($a)->tier_code, (int) $this->item($a)->rate_bp]);
    }

    public function test_packs_ai_points_and_resource(): void
    {
        $this->bind(8, 'STRATEGIC');
        $this->putOn(8, 'BASIC', '+300 days', 'YEAR');
        $this->fund(8, 1_000_000);
        $ai = $this->buy(8, 'PACK', 'PACK_AI_5K');
        $res = $this->buy(8, 'PACK', 'PACK_STORAGE_50G');
        $this->assertSame(['AI_POINTS', 500, 995], [$this->item($ai)->revenue_type, (int) $this->item($ai)->rate_bp, (int) $this->item($ai)->amount_cents]);
        $this->assertSame(['RESOURCE_PACK', 1000, 2990], [$this->item($res)->revenue_type, (int) $this->item($res)->rate_bp, (int) $this->item($res)->amount_cents]);
    }

    public function test_market_official_and_third_party_lines(): void
    {
        $this->bind(9, 'CORE');
        // 行 1 自营 3000（官方应用，核心 20%）；行 2 伙伴应用 7000、平台佣金 20% → 平台得 1400，按核心续费 20% → 280；服务行不分
        $this->fund(9, 20000);
        $no = $this->marketOrder(9, 'MO-C1', 12000, [
            ['line_no' => 1, 'product_id' => 11, 'title' => '自营应用', 'alloc_cents' => 3000],
            ['line_no' => 2, 'product_id' => 12, 'title' => '伙伴应用', 'alloc_cents' => 7000, 'owner_partner_id' => 777, 'partner_company_id' => 70, 'commission_bp' => 2000],
            ['line_no' => 3, 'product_id' => 13, 'title' => '实施服务', 'alloc_cents' => 2000, 'fulfill_type' => 'SERVICE'],
        ])->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => false], $this->gw(9))->assertOk();
        $this->assertSame(['OFFICIAL_APP', 3000, 2000, 600], [$this->item($no, 1)->revenue_type, (int) $this->item($no, 1)->base_cents, (int) $this->item($no, 1)->rate_bp, (int) $this->item($no, 1)->amount_cents]);
        $this->assertSame(['THIRD_PARTY_APP', 1400, 2000, 280], [$this->item($no, 2)->revenue_type, (int) $this->item($no, 2)->base_cents, (int) $this->item($no, 2)->rate_bp, (int) $this->item($no, 2)->amount_cents]);
        $this->assertNull($this->item($no, 3));
        $this->assertSame(2, DB::table('commission_sources')->where('order_no', $no)->count());
    }

    // ---------------- 金额口径、归属、幂等 ----------------

    public function test_gift_money_excluded_and_no_binding_or_orphan_skipped(): void
    {
        $this->bind(10, 'BASIC');
        // 赠送金 100000 + 现金 300000：基数只有现金
        $this->fund(10, 300000, 100000);
        $no = $this->buy(10, 'NEW', 'BASIC_YEAR', true);
        $this->assertSame(299000, (int) DB::table('orders')->where('order_no', $no)->value('paid_cash_cents'));
        $this->assertSame([299000, 44850], [(int) $this->item($no)->base_cents, (int) $this->item($no)->amount_cents]);
        // 全用赠送金：不记来源
        $this->bind(11, 'BASIC');
        $this->fund(11, 0, 50000);
        $this->putOn(11, 'BASIC', '+300 days', 'YEAR');
        $g = $this->buy(11, 'PACK', 'PACK_AI_5K', true);
        $this->assertNull($this->src($g));

        // 无归属
        $this->fund(12, 50000);
        $n = $this->buy(12, 'NEW', 'BASIC_MONTH');
        $this->assertSame(['SKIPPED', 'no_binding'], [$this->src($n)->status, $this->src($n)->skip_reason]);
        $this->assertNull($this->item($n));
        // 孤儿归属
        $this->attr[13] = ['attributed' => false, 'reason' => 'orphan'];
        $this->fund(13, 50000);
        $o = $this->buy(13, 'NEW', 'BASIC_MONTH');
        $this->assertSame(['SKIPPED', 'orphan'], [$this->src($o)->status, $this->src($o)->skip_reason]);
        // 推荐伙伴就是付款企业自己：不计提
        $this->bind(14, 'BASIC', 502, 14);
        $this->fund(14, 50000);
        $s = $this->buy(14, 'NEW', 'BASIC_MONTH');
        $this->assertSame('self_referral', $this->src($s)->skip_reason);
    }

    public function test_idempotent_once_per_payment(): void
    {
        $this->bind(15, 'BASIC');
        $this->fund(15, 100000);
        $no = $this->buy(15, 'NEW', 'BASIC_MONTH');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(15))->assertOk(); // 重复支付请求
        $svc = app(CommissionService::class);
        DB::transaction(fn () => $svc->capture($no));
        $svc->processOrder($no);
        $svc->processOne((int) $this->src($no)->id);
        $svc->processPending();
        $this->assertSame(1, DB::table('commission_sources')->where('order_no', $no)->count());
        $this->assertSame(1, DB::table('commission_items')->where('order_no', $no)->count());
    }

    public function test_partner_unreachable_retries_then_accrues_and_switch_off(): void
    {
        $this->bind(16, 'BASIC');
        $this->partnerDown = true;
        $this->fund(16, 100000);
        $no = $this->buy(16, 'NEW', 'BASIC_MONTH');
        $s = $this->src($no);
        $this->assertSame(['PENDING', 1], [$s->status, (int) $s->attempts]);
        $this->assertNull($this->item($no));
        $this->partnerDown = false;
        $this->goTo('2026-11-10 10:05:00');
        $this->artisan('billing:commission', ['action' => 'run'])->assertSuccessful();
        $this->assertSame('ACCRUED', $this->src($no)->status);
        $this->assertSame(5985, (int) $this->item($no)->amount_cents);
        // 超过重试期 → ERROR，平台可重试
        $this->partnerDown = true;
        $this->bind(17, 'BASIC');
        $this->fund(17, 100000);
        $e = $this->buy(17, 'NEW', 'BASIC_MONTH');
        $this->goTo('2026-11-14 10:00:00');
        app(CommissionService::class)->processPending();
        $this->assertSame('ERROR', $this->src($e)->status);
        $this->partnerDown = false;
        $this->postJson('/api/v1/billing/admin/commission/sources/'.$this->src($e)->id.'/retry', [], $this->admin())->assertOk()->assertJsonPath('data.result', 'accrued');

        // 开关关：不记来源
        config(['billing.commission.enabled' => false]);
        $this->bind(18, 'BASIC');
        $this->fund(18, 100000);
        $off = $this->buy(18, 'NEW', 'BASIC_MONTH');
        $this->assertNull($this->src($off));
    }

    // ---------------- 冷静期、账单、双审、退款 ----------------

    public function test_cooling_statement_dual_review_credit_wallet(): void
    {
        $this->bind(20, 'GROWTH');
        $this->fund(20, 2_000_000);
        $a = $this->buy(20, 'NEW', 'BASIC_YEAR');             // 11-10 付款，冷静期到 11-25 → 进 11 月账单
        $this->goTo('2026-11-20 10:00:00');
        $b = $this->buy(20, 'PACK', 'PACK_AI_50K');            // 11-20 付款，冷静期到 12-05 → 不进 11 月账单
        $this->assertSame(['PENDING', 'PENDING'], [$this->item($a)->status, $this->item($b)->status]);
        // 账期没结束不能出
        $this->postJson('/api/v1/billing/admin/commission/statements/generate', ['period' => '2026-11'], $this->admin())->assertStatus(409)->assertJsonPath('code', 'PERIOD_NOT_CLOSED');

        $this->goTo('2026-12-01 03:00:00');
        $this->artisan('billing:commission', ['action' => 'statements'])->assertSuccessful();
        $st = DB::table('commission_statements')->where('subject_id', 501)->where('period', '2026-11')->first();
        $this->assertNotNull($st);
        $this->assertSame([1, 99750, 99750, 'GENERATED'], [(int) $st->item_count, (int) $st->net_cents, (int) $st->payable_cents, $st->status]);
        $this->assertSame(['IN_STATEMENT', 'PENDING'], [$this->item($a)->status, $this->item($b)->status]);
        // 幂等：再出一次不重复
        $this->artisan('billing:commission', ['action' => 'statements'])->assertSuccessful();
        $this->assertSame(1, DB::table('commission_statements')->where('period', '2026-11')->count());

        // 双审：初审 A、A 不能复核、B 复核入钱包
        $this->postJson("/api/v1/billing/admin/commission/statements/{$st->id}/approve", [], $this->gw(5))->assertStatus(403);
        $this->postJson("/api/v1/billing/admin/commission/statements/{$st->id}/approve", [], $this->admin(900))->assertOk()->assertJsonPath('data.status', 'FIRST_APPROVED');
        $this->postJson("/api/v1/billing/admin/commission/statements/{$st->id}/approve", [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame(0, $this->wallet(7));
        $this->postJson("/api/v1/billing/admin/commission/statements/{$st->id}/approve", ['note' => '核对无误'], $this->admin(901))->assertOk()
            ->assertJsonPath('data.status', 'CREDITED')->assertJsonPath('data.payable_cents', 99750);
        $this->assertSame(99750, $this->wallet(7));
        $this->assertSame('SETTLED', $this->item($a)->status);
        $this->postJson("/api/v1/billing/admin/commission/statements/{$st->id}/approve", [], $this->admin(902))->assertStatus(409);
        $this->assertSame([], app(Reconciler::class)->run(true)['mismatches']);

        // 伙伴端（partner-service 专用口令）看概览 / 账单
        $this->getJson('/api/v1/internal/billing/commission/subjects/501/overview?company_id=7', $this->internal(0, 'partner-service'))->assertOk()
            ->assertJsonPath('data.settled_cents', 99750)->assertJsonPath('data.wallet.available_cents', 99750)->assertJsonPath('data.pending_settlement_cents', 8495);
        $this->getJson('/api/v1/internal/billing/commission/subjects/501/statements', $this->internal(0, 'partner-service'))->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson("/api/v1/internal/billing/commission/subjects/502/statements/{$st->id}", $this->internal(0, 'partner-service'))->assertStatus(404);
        $this->getJson('/api/v1/internal/billing/commission/subjects/501/overview', $this->internal(0, 'ai-service'))->assertStatus(403);
    }

    public function test_refund_in_cooling_reverses_and_after_settlement_claws_back_with_debt(): void
    {
        $this->bind(21, 'BASIC');
        $this->fund(21, 2_000_000);
        $a = $this->buy(21, 'NEW', 'BASIC_YEAR');    // 399000 × 15% = 59850
        // 冷静期内部分退款：直接调减；再全退：VOID
        $this->refundOrder(21, $a, 100000);
        $this->assertSame([44850, 15000, 'PENDING'], [(int) $this->item($a)->amount_cents, (int) $this->item($a)->reversed_cents, $this->item($a)->status]);
        $this->refundOrder(21, $a, 299000);
        $this->assertSame([0, 'VOID'], [(int) $this->item($a)->amount_cents, $this->item($a)->status]);

        // 另一单结算后退款：追偿负数明细，下期抵扣不够 → 欠款，再下期先抵欠款
        $this->bind(22, 'BASIC');
        $this->fund(22, 2_000_000);
        $b = $this->buy(22, 'NEW', 'BASIC_YEAR');    // 59850
        $this->goTo('2026-12-01 03:00:00');
        $gen = app(CommissionStatementService::class)->generate('2026-11');
        $this->assertSame(1, $gen['generated']);
        $sid = (int) DB::table('commission_statements')->where('period', '2026-11')->value('id');
        $svc = app(CommissionStatementService::class);
        $svc->approve($sid, 900);
        $svc->approve($sid, 901);
        $this->assertSame(59850, $this->wallet(7));
        $this->refundOrder(22, $b, 399000);
        $cb = DB::table('commission_items')->where('order_no', $b)->where('item_type', 'CLAWBACK')->first();
        $this->assertSame([-59850, 'DUE'], [(int) $cb->amount_cents, $cb->status]);
        $this->assertSame(59850, (int) $this->item($b)->reversed_cents);
        // 重复回调同一退款：不重复追偿
        DB::transaction(fn () => app(CommissionService::class)->onRefund('order:'.$b, 399000, 'refund:'.DB::table('refunds')->where('order_no', $b)->value('refund_no')));
        $this->assertSame(1, DB::table('commission_items')->where('order_no', $b)->where('item_type', 'CLAWBACK')->count());

        // 12 月新计提 5985（基础月付），追偿 59850 → 净 −53865 → 欠款
        $this->goTo('2026-12-05 10:00:00');
        app(\App\Billing\SubscriptionService::class)->assign(22, 'FREE', null, 'MONTH', 0, 'test');
        $c = $this->buy(22, 'NEW', 'BASIC_MONTH');
        $this->assertSame('RENEWAL', $this->item($c)->revenue_type);       // 以前付过（虽然退了）
        $this->goTo('2027-01-01 03:00:00');
        $svc->generate('2026-12');
        $st = DB::table('commission_statements')->where('period', '2026-12')->first();
        $this->assertSame([3990 - 59850, 0], [(int) $st->net_cents, (int) $st->payable_cents]);
        $svc->approve((int) $st->id, 900);
        $svc->approve((int) $st->id, 902);
        $this->assertSame(59850, $this->wallet(7));    // 钱包不动（追偿不从钱包扣）
        $this->assertSame(55860, (int) DB::table('commission_debts')->where('status', 'OPEN')->sum('remaining_cents'));

        // 1 月重新买年付（续费比例，基础 10% = 39900）→ 先抵欠款 39900，余下欠款 15960
        $this->goTo('2027-01-02 10:00:00');
        app(\App\Billing\SubscriptionService::class)->assign(22, 'FREE', null, 'MONTH', 0, 'test');
        $d = $this->buy(22, 'NEW', 'BASIC_YEAR');
        $this->assertSame(39900, (int) $this->item($d)->amount_cents);
        $this->goTo('2027-02-01 03:00:00');
        $svc->generate('2027-01');
        $st = DB::table('commission_statements')->where('period', '2027-01')->first();
        $svc->approve((int) $st->id, 900);
        $r = $svc->approve((int) $st->id, 901);
        $this->assertSame([39900, 0, 'CREDITED'], [$r['debt_offset_cents'], $r['payable_cents'], $r['status']]);
        $this->assertSame(15960, (int) DB::table('commission_debts')->where('status', 'OPEN')->sum('remaining_cents'));
    }

    public function test_reject_returns_items_and_market_refund_reverses_line(): void
    {
        $this->bind(23, 'CORE');
        $this->fund(23, 20000);
        $no = $this->marketOrder(23, 'MO-C2', 10000)->assertOk()->json('data.order_no');   // 行 1 自营 3000、行 2 伙伴 7000（佣金 20%）
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => false], $this->gw(23))->assertOk();
        $this->assertSame(600, (int) $this->item($no, 1)->amount_cents);
        // 市场退款：行 1 退 1500 现金 → 自营佣金冲 300
        $rno = $this->postJson("/api/v1/internal/billing/market/orders/MO-C2/refunds", ['idempotency_key' => 'c2', 'lines' => [['line_no' => 1, 'amount_cents' => 1500]], 'reason' => 'x', 'operator_id' => 61], $this->mh())
            ->assertOk()->json('data.refund_no');
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rno}/approve", [], $this->admin(900))->assertOk();
        $this->assertSame([300, 300], [(int) $this->item($no, 1)->amount_cents, (int) $this->item($no, 1)->reversed_cents]);

        $this->goTo('2026-12-01 03:00:00');
        $svc = app(CommissionStatementService::class);
        $svc->generate('2026-11');
        $st = DB::table('commission_statements')->where('period', '2026-11')->first();
        $this->assertSame(300 + 280, (int) $st->net_cents);
        $this->postJson("/api/v1/billing/admin/commission/statements/{$st->id}/reject", [], $this->admin(900))->assertStatus(422);
        $this->postJson("/api/v1/billing/admin/commission/statements/{$st->id}/reject", ['reason' => '金额有疑问'], $this->admin(900))->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertSame(['DUE', null], [$this->item($no, 1)->status, $this->item($no, 1)->statement_id]);
        // 驳回后可以重出（同一账期新一张）
        $svc->generate('2026-11');
        $this->assertSame(2, DB::table('commission_statements')->where('period', '2026-11')->count());
        $this->assertSame(1, DB::table('commission_statements')->where('period', '2026-11')->where('live_key', 1)->count());
        // 平台列表 / 明细 / 汇总
        $this->getJson('/api/v1/billing/admin/commission/items?subject_id=501', $this->admin())->assertOk()->assertJsonPath('data.total', 2);
        $this->getJson('/api/v1/billing/admin/commission/statements?period=2026-11', $this->admin())->assertOk()->assertJsonPath('data.total', 2);
        $this->getJson('/api/v1/billing/admin/commission/summary', $this->admin())->assertOk()->assertJsonPath('data.statements_pending', 1);
        $this->getJson('/api/v1/billing/admin/commission/rules', $this->gw(23))->assertStatus(403);
    }

    // ---------------- 分成规则双审 / 上限 / 单调（FD2 遗留 P2-1） ----------------

    /** @return list<array<string, mixed>> 当前规则，按 (类型, 等级) 改比例 */
    private function rulesWith(array $set): array
    {
        $rules = $this->getJson('/api/v1/billing/admin/commission/rules', $this->admin())->assertOk()->json('data.rules');
        foreach ($rules as &$r) {
            $k = $r['revenue_type'].'|'.$r['tier_code'];
            if (isset($set[$k])) {
                $r['rate_bp'] = $set[$k];
            }
        }
        unset($r);

        return $rules;
    }

    private function audits(string $action): int
    {
        return DB::table('audit_logs')->where('action', $action)->count();
    }

    public function test_rule_change_needs_second_admin_and_pending_keeps_old_version(): void
    {
        $this->bind(6, 'CORE');
        $this->fund(6, 5_000_000);
        $this->buy(6, 'NEW', 'BASIC_YEAR');

        $rules = $this->rulesWith(['RENEWAL|CORE' => 2200]);
        $id = $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $rules, 'note' => '核心续费 22%', 'base_version' => 1], $this->admin(900))
            ->assertOk()->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.base_version', 1)
            ->assertJsonPath('data.diff', [['revenue_type' => 'RENEWAL', 'tier_code' => 'CORE', 'from_bp' => 2000, 'to_bp' => 2200]])->json('data.id');
        $this->assertSame(1, $this->audits('commission.rules.submit'));

        // 待审期间：当前版本仍是 v1，计提按 v1（核心续费 20%）
        $this->getJson('/api/v1/billing/admin/commission/rules', $this->admin(900))->assertOk()->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.pending_change.id', $id)->assertJsonPath('data.pending_change.requested_by_me', true)->assertJsonPath('data.max_rate_bp', 5000);
        $this->getJson('/api/v1/billing/admin/commission/rules', $this->admin(901))->assertOk()->assertJsonPath('data.pending_change.requested_by_me', false);
        $renew = $this->buy(6, 'RENEW', 'BASIC_YEAR');
        $i = $this->item($renew);
        $this->assertSame(['CORE', 2000, 1], [$i->tier_code, (int) $i->rate_bp, (int) $i->rule_version]);

        // 已有待审单时不能再提
        $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $rules, 'base_version' => 1], $this->admin(902))->assertStatus(409)->assertJsonPath('code', 'CHANGE_PENDING');

        // 自审被拒
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$id}/approve", [], $this->admin(900))->assertStatus(403)->assertJsonPath('code', 'TWO_PERSON_REQUIRED');
        $this->assertSame(1, DB::table('commission_rule_sets')->count());

        // 另一位管理员复核通过 → v2 生效，created_by = 提交人
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$id}/approve", ['note' => '同意'], $this->admin(901))->assertOk()
            ->assertJsonPath('data.status', 'APPROVED')->assertJsonPath('data.reviewed_by', 901)->assertJsonPath('data.result_version', 2)
            ->assertJsonPath('data.rule_set.version', 2);
        $this->assertSame(900, (int) DB::table('commission_rule_sets')->where('version', 2)->value('created_by'));
        $this->assertSame('RETIRED', DB::table('commission_rule_sets')->where('version', 1)->value('status'));
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$id}/approve", [], $this->admin(902))->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');
        $this->assertSame(1, $this->audits('commission.rules.approve'));

        // 之后的付款按 v2；之前的明细不变
        Carbon::setTestNow(now()->addMinute());
        $renew2 = $this->buy(6, 'RENEW', 'BASIC_YEAR');
        $this->assertSame([2200, 2], [(int) $this->item($renew2)->rate_bp, (int) $this->item($renew2)->rule_version]);
        $this->assertSame(2000, (int) $this->item($renew)->rate_bp);
        $this->getJson('/api/v1/billing/admin/commission/rules', $this->admin())->assertOk()->assertJsonPath('data.pending_change', null);
    }

    public function test_rule_change_reject_does_not_take_effect(): void
    {
        $rules = $this->rulesWith(['AI_POINTS|*' => 800]);
        $id = $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $rules, 'base_version' => 1], $this->admin(900))->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$id}/reject", [], $this->admin(901))->assertStatus(422);
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$id}/reject", ['reason' => '   '], $this->admin(901))->assertStatus(422);
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$id}/reject", ['reason' => 'AI 点数不调'], $this->admin(901))->assertOk()
            ->assertJsonPath('data.status', 'REJECTED')->assertJsonPath('data.reject_reason', 'AI 点数不调')->assertJsonPath('data.result_version', null);
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$id}/approve", [], $this->admin(902))->assertStatus(409)->assertJsonPath('code', 'CHANGE_NOT_PENDING');
        $this->assertSame(1, DB::table('commission_rule_sets')->count());
        $this->assertSame(1, $this->audits('commission.rules.reject'));
        $this->getJson('/api/v1/billing/admin/commission/rules', $this->admin())->assertOk()->assertJsonPath('data.version', 1)->assertJsonPath('data.pending_change', null);
        $this->getJson('/api/v1/billing/admin/commission/rules/changes', $this->admin(900))->assertOk()
            ->assertJsonPath('data.items.0.status', 'REJECTED')->assertJsonPath('data.items.0.requested_by_me', true);

        // 拒绝后可以重新提交；提交后版本被别人先改了，复核时报过时
        $id2 = $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $rules, 'base_version' => 1], $this->admin(900))->assertOk()->json('data.id');
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$id2}/approve", [], $this->admin(901))->assertOk();
        $this->assertEquals(800, DB::table('commission_rules')->where('version', 2)->where('revenue_type', 'AI_POINTS')->value('rate_bp'));
        $this->getJson('/api/v1/billing/admin/commission/rules', $this->gw(23))->assertStatus(403);
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$id2}/approve", [], $this->gw(23, 901))->assertStatus(403);
    }

    public function test_rule_rate_cap_and_tier_monotonic(): void
    {
        // 超上限（默认 50%）
        $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $this->rulesWith(['FIRST_PURCHASE|STRATEGIC' => 5001]), 'base_version' => 1], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'RATE_ABOVE_CAP')->assertJsonPath('data.max_rate_bp', 5000);
        $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $this->rulesWith(['AI_POINTS|*' => 10000]), 'base_version' => 1], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'RATE_ABOVE_CAP');
        // 单调：成长 < 基础
        $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $this->rulesWith(['FIRST_PURCHASE|GROWTH' => 1000]), 'base_version' => 1], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'RATE_NOT_MONOTONIC')->assertJsonPath('data.tier_code', 'GROWTH');
        // 战略 < 核心
        $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $this->rulesWith(['OFFICIAL_APP|STRATEGIC' => 1900]), 'base_version' => 1], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'RATE_NOT_MONOTONIC');
        // 统一比例 * + 单独等级：等级比 * 低也算倒挂（BASIC 用 *=1000，GROWTH 单写 900）
        $mixed = [['revenue_type' => 'RESOURCE_PACK', 'tier_code' => '*', 'rate_bp' => 1000], ['revenue_type' => 'RESOURCE_PACK', 'tier_code' => 'GROWTH', 'rate_bp' => 900]];
        $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $mixed], $this->admin())->assertStatus(422)->assertJsonPath('code', 'RATE_NOT_MONOTONIC');
        // 相等允许；老板方案默认值本身合格
        $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $this->rulesWith(['FIRST_PURCHASE|GROWTH' => 1500]), 'base_version' => 1], $this->admin())
            ->assertOk()->assertJsonPath('data.status', 'PENDING');
        $this->assertSame(0, DB::table('commission_rule_sets')->where('version', '>', 1)->count());
        $this->assertSame(1, DB::table('commission_rule_changes')->count());

        // 上限可配：调到 60% 后 55% 可以提交；复核时上限又调回 50% → 复核按当前上限再校验
        DB::table('commission_rule_changes')->update(['status' => 'REJECTED', 'review_note' => 'x']);
        config(['billing.commission.max_rate_bp' => 6000]);
        $id = $this->putJson('/api/v1/billing/admin/commission/rules', ['rules' => $this->rulesWith(['FIRST_PURCHASE|STRATEGIC' => 5500]), 'base_version' => 1], $this->admin(900))
            ->assertOk()->json('data.id');
        config(['billing.commission.max_rate_bp' => 5000]);
        $this->postJson("/api/v1/billing/admin/commission/rules/changes/{$id}/approve", [], $this->admin(901))->assertStatus(422)->assertJsonPath('code', 'RATE_ABOVE_CAP');
        $this->assertSame('PENDING', DB::table('commission_rule_changes')->where('id', $id)->value('status'));
    }
}
