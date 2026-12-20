<?php

namespace Tests\Feature;

use App\Billing\Commission\CommissionService;
use App\Billing\Commission\CommissionStatementService;
use App\Billing\Commission\DistributionService;
use App\Billing\Market\SettlementService;
use App\Billing\Market\StatementService;
use App\Billing\Reconciler;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 官网 Q4 · 商品分销佣金（product/29 J6；product/site-handoff/Q4-分销接口.md §6）：
 * 计算顺序（平台抽成 → 卖家到手 → 扣分销佣金）与四舍五入、卖家代扣行、冷静期 / 先收后扣、月结双审入钱包、
 * 部分 / 全额退款冲销、计提前退款、已结算后退款追偿 + 卖家冲回、重复计提幂等、对账恒等式、自买自卖 / 分销人异常 / partner 不通、
 * 开关独立、OFFICIAL_SITE_THEME 同 OFFICIAL_APP、既有类型不受影响、建单校验。
 */
class DistributionCommissionTest extends TestCase
{
    use MarketHelpers;

    /** @var array<int, array<string, mixed>> */
    private array $subjects = [];

    /** @var array<int, array<string, mixed>> */
    private array $attr = [];

    private bool $partnerDown = false;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-11-10 10:00:00', 'Asia/Shanghai'));
        config(['billing.partner.service_url' => 'http://partner.test', 'billing.partner.internal_token' => 'pt']);
        Http::fake([
            'partner.test/api/v1/internal/partner/distribution/subject*' => function ($req) {
                if ($this->partnerDown) {
                    return Http::response(['code' => 'UPSTREAM_UNAVAILABLE'], 503);
                }
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);
                $sid = (int) ($q['subject_id'] ?? 0);

                return Http::response(['code' => 'OK', 'data' => $this->subjects[$sid] ?? ['subject_id' => $sid, 'partner_company_id' => 61, 'active' => true]]);
            },
            'partner.test/api/v1/internal/partner/commission/attribution*' => function ($req) {
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);

                return Http::response(['code' => 'OK', 'data' => $this->attr[(int) ($q['company_id'] ?? 0)] ?? ['attributed' => false, 'reason' => 'no_binding']]);
            },
            '*' => Http::response(['code' => 'OK']),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function goTo(string $at): void
    {
        Carbon::setTestNow(Carbon::parse($at, 'Asia/Shanghai'));
    }

    /**
     * 伙伴 501（卖家）的官网区块，结算基数 10013、平台抽成 20% → P = 2003、N = 8010；分销人 601，比例 25% → D = round(2002.5) = 2003。
     */
    private function distOrder(int $cid, string $mno, array $over = [], int $alloc = 10013): string
    {
        $this->fund($cid, $alloc + 5000);
        $no = $this->marketOrder($cid, $mno, $alloc, [$over + [
            'line_no' => 1, 'product_id' => 12, 'title' => '伙伴官网区块', 'alloc_cents' => $alloc, 'owner_type' => 'PARTNER', 'owner_partner_id' => 501,
            'commission_bp' => 2000, 'product_kind' => 'TEMPLATE:site_section', 'distributor_partner_id' => 601, 'distributor_company_id' => 61, 'dist_rate_bp' => 2500,
        ]])->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => false], $this->gw($cid))->assertOk()->assertJsonPath('data.status', 'PAID');

        return $no;
    }

    private function item(string $no, string $type = 'ACCRUAL'): ?object
    {
        return DB::table('commission_items')->where('order_no', $no)->where('revenue_type', 'DISTRIBUTION')->where('item_type', $type)->orderBy('id')->first();
    }

    private function deduct(string $no): ?object
    {
        return DB::table('partner_settlement_items')->where('order_no', $no)->where('item_type', 'DIST_DEDUCT')->whereNull('parent_item_id')->first();
    }

    private function sale(string $mno, int $basis, string $due): void
    {
        $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => [[
            'idempotency_key' => $mno.':1:501:0:SALE', 'item_type' => 'SALE', 'order_no' => $mno, 'market_order_no' => $mno, 'line_no' => 1,
            'partner_subject_id' => 501, 'product_id' => 12, 'basis_cents' => $basis, 'commission_bp' => 2000, 'settle_due_at' => $due,
            'settle_mode' => 'RESALE', 'line_final' => true,
        ]]], $this->mh())->assertOk();
    }

    private function refund(string $mno, string $key, int $amount): void
    {
        $this->postJson("/api/v1/internal/billing/market/orders/{$mno}/refunds", ['idempotency_key' => $key, 'lines' => [['line_no' => 1, 'amount_cents' => $amount]],
            'reason' => '退款', 'operator_id' => 61, 'approver_id' => 62], $this->mh())->assertOk()->assertJsonPath('data.status', 'REFUNDED');
    }

    private function wallet(int $cid): int
    {
        return (int) DB::table('typed_wallets')->where('company_id', $cid)->where('wallet_code', 'PROMO_EARNINGS')->value('available_cents');
    }

    private function identityOk(): void
    {
        $this->assertSame([], app(DistributionService::class)->identityIssues());
        $this->assertSame([], app(Reconciler::class)->checkSettlement());
    }

    // ---------------- 计算顺序、四舍五入、代扣行 ----------------

    public function test_order_platform_cut_then_seller_net_then_distribution_with_half_up(): void
    {
        $no = $this->distOrder(5, 'MO-D1');
        $this->assertSame([2003, 8010], DistributionService::sellerNet(10013, 2000));
        $this->assertSame(2003, DistributionService::estimate(10013, 2000, 2500)); // 8010 × 25% = 2002.5 → 2003（half-up）
        $line = $this->line($no, 1);
        $this->assertSame([601, 61, 2500, 'TEMPLATE:SITE_SECTION'], [(int) $line->distributor_partner_id, (int) $line->distributor_company_id, (int) $line->dist_rate_bp, $line->product_kind]);
        $src = DB::table('commission_sources')->where('source_key', 'dist:'.$no.':1')->first();
        $this->assertSame(['ACCRUED', 8010, 10013, 601, 2500], [$src->status, (int) $src->base_cents, (int) $src->paid_cash_cents, (int) $src->subject_id, (int) $src->rate_bp]);
        $i = $this->item($no);
        $this->assertSame(['DISTRIBUTION', 601, 61, 2500, 8010, 2003, 'PENDING', 'DIST', 0], [$i->revenue_type, (int) $i->subject_id, (int) $i->partner_company_id,
            (int) $i->rate_bp, (int) $i->base_cents, (int) $i->amount_cents, $i->status, $i->tier_code, (int) $i->rule_version]);
        $this->assertSame('2026-11-25', Carbon::parse($i->cooling_ends_at)->setTimezone('Asia/Shanghai')->toDateString());
        $d = $this->deduct($no);
        $this->assertSame([501, 0, 2003, -2003, 'WAITING'], [(int) $d->partner_subject_id, (int) $d->basis_cents, (int) $d->commission_cents, (int) $d->amount_cents, $d->status]);
        // 平台抽成不动：卖家销售明细照旧按 20% 算 P；分销只动卖家到手
        $this->sale('MO-D1', 10013, now()->addDays(7)->toIso8601String());
        $s = DB::table('partner_settlement_items')->where('order_no', $no)->where('item_type', 'SALE')->first();
        $this->assertSame([2003, 8010], [(int) $s->commission_cents, (int) $s->amount_cents]);
        $this->assertSame('商品分销佣金（卖家设置比例）', CommissionService::presentItem($i)['revenue_type_name']);
        $this->identityOk();
    }

    /** F3（E07 P2-10）：卖家待结算合计要扣掉冷静期内（WAITING）的分销代扣，并单列 */
    public function test_seller_summary_subtracts_waiting_distribution_deduct(): void
    {
        $this->distOrder(5, 'MO-DS');
        $this->sale('MO-DS', 10013, now()->addDays(7)->toIso8601String());
        $s = app(SettlementService::class)->summary(501);
        $this->assertSame(8010, $s['pending_cents']);
        $this->assertSame(-2003, $s['dist_deduct_waiting_cents']);
        $this->assertSame(8010 - 2003, $s['unsettled_cents']);
    }

    public function test_create_order_validation(): void
    {
        $this->fund(5, 50000);
        $base = ['line_no' => 1, 'product_id' => 12, 'title' => 'x', 'alloc_cents' => 1000, 'owner_type' => 'PARTNER', 'owner_partner_id' => 501, 'commission_bp' => 2000];
        // 平台官方商品不开商品分销
        $this->marketOrder(5, 'MO-V1', 1000, [['line_no' => 1, 'product_id' => 11, 'title' => 'x', 'alloc_cents' => 1000, 'distributor_partner_id' => 601, 'dist_rate_bp' => 1000]])
            ->assertStatus(422)->assertJsonPath('code', 'INVALID_LINES');
        // 卖家分销自己的商品
        $this->marketOrder(5, 'MO-V2', 1000, [$base + ['distributor_partner_id' => 501, 'dist_rate_bp' => 1000]])->assertStatus(422);
        // 超 30%、非整数百分比
        $this->marketOrder(5, 'MO-V3', 1000, [$base + ['distributor_partner_id' => 601, 'dist_rate_bp' => 3100]])->assertStatus(422);
        $this->marketOrder(5, 'MO-V4', 1000, [$base + ['distributor_partner_id' => 601, 'dist_rate_bp' => 1550]])->assertStatus(422);
        $this->marketOrder(5, 'MO-V5', 1000, [$base + ['distributor_partner_id' => 601, 'dist_rate_bp' => 3000]])->assertOk();
        $this->assertSame(0, DB::table('orders')->whereIn('ref_id', ['MO-V1', 'MO-V2', 'MO-V3', 'MO-V4'])->count());
    }

    // ---------------- 冷静期、先收后扣、月结双审、卖家结算 ----------------

    public function test_cooling_seller_deduct_waits_for_sale_then_statements_and_wallet(): void
    {
        $no = $this->distOrder(5, 'MO-D2');
        $this->sale('MO-D2', 10013, now()->addDays(7)->toIso8601String()); // 售后期到 11-17
        $svc = app(CommissionService::class);

        $this->goTo('2026-11-26 10:00:00');
        $svc->processPending();
        $this->assertSame('WAITING', $this->deduct($no)->status); // 冷静期过了，但卖家销售明细还没到期（没 sweep）
        app(SettlementService::class)->sweepDue();
        $svc->processPending();
        $this->assertSame('DUE', $this->deduct($no)->status);

        $this->goTo('2026-12-01 03:00:00');
        $gen = app(CommissionStatementService::class)->generate('2026-11');
        $this->assertSame(1, $gen['generated']);
        $st = DB::table('commission_statements')->where('subject_id', 601)->first();
        $this->assertSame(2003, (int) $st->net_cents);
        $this->postJson("/api/v1/billing/admin/commission/statements/{$st->id}/approve", [], $this->admin(900))->assertOk();
        $this->postJson("/api/v1/billing/admin/commission/statements/{$st->id}/approve", [], $this->admin(900))->assertStatus(409);
        $this->postJson("/api/v1/billing/admin/commission/statements/{$st->id}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'CREDITED');
        $this->assertSame(2003, $this->wallet(61));
        $this->assertSame('SETTLED', $this->item($no)->status);

        $r = app(StatementService::class)->generateFor(501, 'PURCHASE_PAYABLE', 'M202612', true);
        $this->assertSame(8010 - 2003, $r['items_cents']);  // 卖家实得 = 到手 − 分销佣金
        $this->assertSame(8010 - 2003, $r['payable_cents']);
        $this->identityOk();
        $this->assertSame([], app(Reconciler::class)->checkCompany(61));
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));

        // 报表 / 伙伴汇总
        $this->getJson('/api/v1/internal/billing/commission/subjects/601/distribution', $this->internal(0, 'partner-service'))->assertOk()
            ->assertJsonPath('data.settled_cents', 2003)->assertJsonPath('data.items', 1);
        $this->getJson('/api/v1/internal/billing/commission/subjects/601/distribution', $this->internal(0, 'ai-service'))->assertStatus(403);
        $this->getJson('/api/v1/billing/admin/commission/distribution', $this->admin())->assertOk()
            ->assertJsonPath('data.identity_ok', true)->assertJsonPath('data.totals.accrued_cents', 2003)
            ->assertJsonPath('data.by_seller.0.deducted_cents', 2003);
        $this->getJson('/api/v1/billing/admin/commission/distribution', $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/billing/admin/commission/items?revenue_type=DISTRIBUTION', $this->admin())->assertOk()->assertJsonPath('data.total', 1);
    }

    // ---------------- 退款：冷静期内部分 / 全额、计提前退款 ----------------

    public function test_partial_then_full_refund_in_cooling_reverses_both_sides(): void
    {
        $no = $this->distOrder(5, 'MO-D3');
        $this->refund('MO-D3', 'r1', 5006); // 累计 5006 / 10013 → 应冲 round(2003 × 0.49995) = 1001
        $this->assertSame([1002, 1001, 'PENDING'], [(int) $this->item($no)->amount_cents, (int) $this->item($no)->reversed_cents, $this->item($no)->status]);
        $this->assertSame([1002, -1002, 'WAITING'], [(int) $this->deduct($no)->commission_cents, (int) $this->deduct($no)->amount_cents, $this->deduct($no)->status]);
        $this->identityOk();
        // 同一退款单重放：不重复冲
        $this->refund('MO-D3', 'r1', 5006);
        app(DistributionService::class)->onLineRefund($no, 1, 'mrefund:'.DB::table('market_refunds')->where('order_no', $no)->value('refund_no'));
        $this->assertSame(1002, (int) $this->item($no)->amount_cents);
        // 剩下全退：冲干净，不留尾差
        $this->refund('MO-D3', 'r2', 5007);
        $this->assertSame([0, 2003, 'VOID'], [(int) $this->item($no)->amount_cents, (int) $this->item($no)->reversed_cents, $this->item($no)->status]);
        $this->assertSame([0, 0, 'VOID'], [(int) $this->deduct($no)->commission_cents, (int) $this->deduct($no)->amount_cents, $this->deduct($no)->status]);
        $this->identityOk();
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
    }

    public function test_refund_before_accrual_reduces_base_and_later_refund_uses_remaining_ratio(): void
    {
        $this->partnerDown = true;
        $no = $this->distOrder(5, 'MO-D4');
        $src = DB::table('commission_sources')->where('source_key', 'dist:'.$no.':1')->first();
        $this->assertSame('PENDING', $src->status);
        $this->refund('MO-D4', 'r1', 3000);
        $this->assertSame('BEFORE_ACCRUAL', DB::table('commission_refunds')->where('source_key', 'dist:'.$no.':1')->value('mode'));
        $this->partnerDown = false;
        $this->goTo('2026-11-10 11:00:00');
        app(CommissionService::class)->processPending();
        // 基数 8010 − round(8010 × 3000 / 10013) = 8010 − 2400 = 5610；佣金 round(5610 × 25%) = round(1402.5) = 1403
        $i = $this->item($no);
        $this->assertSame([5610, 1403], [(int) $i->base_cents, (int) $i->amount_cents]);
        $this->assertSame(-1403, (int) $this->deduct($no)->amount_cents);
        $this->refund('MO-D4', 'r2', 3500); // 计提后再退 3500 / 剩余 7013 → 应冲 round(1403 × 3500 / 7013) = 700
        $this->assertSame([703, 700], [(int) $this->item($no)->amount_cents, (int) $this->item($no)->reversed_cents]);
        $this->refund('MO-D4', 'r3', 3513); // 全退
        $this->assertSame([0, 'VOID'], [(int) $this->item($no)->amount_cents, $this->item($no)->status]);
        $this->identityOk();
    }

    // ---------------- 已结算后退款：追偿 + 卖家冲回 ----------------

    public function test_refund_after_settlement_claws_back_and_returns_seller_deduction(): void
    {
        $no = $this->distOrder(5, 'MO-D5');
        $this->sale('MO-D5', 10013, now()->addDays(7)->toIso8601String());
        $this->goTo('2026-11-26 10:00:00');
        app(SettlementService::class)->sweepDue();
        app(CommissionService::class)->processPending();
        $this->goTo('2026-12-01 03:00:00');
        app(CommissionStatementService::class)->generate('2026-11');
        $st = DB::table('commission_statements')->where('subject_id', 601)->first();
        app(CommissionStatementService::class)->approve((int) $st->id, 900);
        app(CommissionStatementService::class)->approve((int) $st->id, 901);
        app(StatementService::class)->generateFor(501, 'PURCHASE_PAYABLE', 'M202612', true);
        $this->assertSame(['SETTLED', 'IN_STATEMENT'], [$this->item($no)->status, $this->deduct($no)->status]);

        // 结算后退一半（经销退款冲回卖家销售明细由 market 推 reverse，这里只看分销两侧）
        $this->refund('MO-D5', 'r1', 5006);
        $cb = $this->item($no, 'CLAWBACK');
        $this->assertSame([-1001, 'DUE'], [(int) $cb->amount_cents, $cb->status]);
        $this->assertSame([2003, 1001], [(int) $this->item($no)->amount_cents, (int) $this->item($no)->reversed_cents]);
        $rev = DB::table('partner_settlement_items')->where('order_no', $no)->where('item_type', 'DIST_DEDUCT')->whereNotNull('parent_item_id')->first();
        $this->assertSame([1001, -1001, 0, 'DUE'], [(int) $rev->amount_cents, (int) $rev->commission_cents, (int) $rev->basis_cents, $rev->status]);
        $this->identityOk();

        // 下期：追偿多于计提 → 记欠款
        $this->goTo('2027-01-01 03:00:00');
        app(CommissionStatementService::class)->generate('2026-12');
        $st2 = DB::table('commission_statements')->where('subject_id', 601)->where('period', '2026-12')->first();
        $this->assertSame(-1001, (int) $st2->net_cents);
        app(CommissionStatementService::class)->approve((int) $st2->id, 900);
        app(CommissionStatementService::class)->approve((int) $st2->id, 901);
        $this->assertSame(1001, (int) DB::table('commission_debts')->where('subject_id', 601)->where('status', 'OPEN')->sum('remaining_cents'));
        $this->assertSame(2003, $this->wallet(61)); // 已入钱包的不倒扣，下期先抵
        $this->identityOk();
    }

    // ---------------- 幂等、自买自卖、分销人异常、partner 不通、开关 ----------------

    public function test_idempotent_accrual(): void
    {
        $no = $this->distOrder(5, 'MO-D6');
        $svc = app(CommissionService::class);
        $this->assertSame(0, $svc->capture($no));
        $svc->processOrder($no);
        $svc->processPending();
        $this->assertSame(0, app(DistributionService::class)->capture($no));
        $this->assertSame(1, DB::table('commission_sources')->where('order_no', $no)->where('revenue_type', 'DISTRIBUTION')->count());
        $this->assertSame(1, DB::table('commission_items')->where('order_no', $no)->where('revenue_type', 'DISTRIBUTION')->count());
        $this->assertSame(1, DB::table('partner_settlement_items')->where('order_no', $no)->where('item_type', 'DIST_DEDUCT')->count());
        // 重复付款请求
        $this->assertLessThan(500, $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => false], $this->gw(5))->status());
        $this->assertSame(1, DB::table('commission_items')->where('order_no', $no)->count());
        $this->identityOk();
    }

    public function test_self_purchase_inactive_distributor_and_partner_down(): void
    {
        // 分销人企业自己买：不计提
        $self = $this->distOrder(61, 'MO-D7');
        $this->assertSame(['SKIPPED', 'self_purchase'], [DB::table('commission_sources')->where('order_no', $self)->value('status'), DB::table('commission_sources')->where('order_no', $self)->value('skip_reason')]);
        $this->assertNull($this->deduct($self));
        // 分销人被拉黑
        $this->subjects[602] = ['subject_id' => 602, 'partner_company_id' => 62, 'active' => false, 'reason' => 'blacklisted'];
        $bad = $this->distOrder(5, 'MO-D8', ['distributor_partner_id' => 602, 'distributor_company_id' => 62]);
        $this->assertSame('subject_inactive:blacklisted', DB::table('commission_sources')->where('order_no', $bad)->value('skip_reason'));
        // partner 不通：重试，恢复后计提；partner 回的企业号为准
        $this->partnerDown = true;
        $this->subjects[603] = ['subject_id' => 603, 'partner_company_id' => 63, 'active' => true];
        $no = $this->distOrder(5, 'MO-D9', ['distributor_partner_id' => 603, 'distributor_company_id' => 999]);
        $src = DB::table('commission_sources')->where('order_no', $no)->first();
        $this->assertSame(['PENDING', 1], [$src->status, (int) $src->attempts]);
        $this->partnerDown = false;
        $this->goTo('2026-11-10 12:00:00');
        app(CommissionService::class)->processPending();
        $this->assertSame(63, (int) $this->item($no)->partner_company_id);
        $this->identityOk();
    }

    public function test_switches_are_independent(): void
    {
        config(['billing.commission.distribution_enabled' => false]);
        $off = $this->distOrder(5, 'MO-D10');
        $this->assertSame(0, DB::table('commission_sources')->where('order_no', $off)->where('revenue_type', 'DISTRIBUTION')->count());
        config(['billing.commission.distribution_enabled' => true, 'billing.commission.enabled' => false]);
        $on = $this->distOrder(5, 'MO-D11');
        $this->assertSame(2003, (int) $this->item($on)->amount_cents);
        // 关掉分销开关后，已登记的退款冲销照常
        config(['billing.commission.distribution_enabled' => false]);
        $this->refund('MO-D11', 'r1', 10013);
        $this->assertSame('VOID', $this->item($on)->status);
        $this->identityOk();
    }

    // ---------------- OFFICIAL_SITE_THEME 与既有类型 ----------------

    public function test_official_site_theme_uses_official_app_rate_and_existing_types_unchanged(): void
    {
        $this->attr[9] = ['attributed' => true, 'subject_id' => 701, 'partner_company_id' => 71, 'binding_id' => 1,
            'tier' => ['code' => 'CORE', 'first_rate_bp' => 1, 'renew_rate_bp' => 1, 'app_rate_bp' => 1, 'source' => 'n1']];
        $rulesBefore = DB::table('commission_rules')->count();
        $this->fund(9, 30000);
        $no = $this->marketOrder(9, 'MO-T1', 22013, [
            ['line_no' => 1, 'product_id' => 21, 'title' => '官方收费主题', 'alloc_cents' => 3000, 'product_kind' => 'TEMPLATE:site_theme'],
            ['line_no' => 2, 'product_id' => 11, 'title' => '官方应用', 'alloc_cents' => 9000],
            ['line_no' => 3, 'product_id' => 12, 'title' => '伙伴区块', 'alloc_cents' => 10013, 'owner_type' => 'PARTNER', 'owner_partner_id' => 501, 'commission_bp' => 2000,
                'distributor_partner_id' => 601, 'distributor_company_id' => 61, 'dist_rate_bp' => 2500],
        ])->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => false], $this->gw(9))->assertOk();
        $get = fn (int $l, string $t) => DB::table('commission_items')->where('order_no', $no)->where('line_no', $l)->where('revenue_type', $t)->first();
        $this->assertSame([2000, 600], [(int) $get(1, 'OFFICIAL_SITE_THEME')->rate_bp, (int) $get(1, 'OFFICIAL_SITE_THEME')->amount_cents]);
        $this->assertSame([2000, 1800], [(int) $get(2, 'OFFICIAL_APP')->rate_bp, (int) $get(2, 'OFFICIAL_APP')->amount_cents]);
        // 伙伴行：推荐分佣（平台佣金部分）与商品分销并存，互不影响
        $this->assertSame([2003, 2000, 401], [(int) $get(3, 'THIRD_PARTY_APP')->base_cents, (int) $get(3, 'THIRD_PARTY_APP')->rate_bp, (int) $get(3, 'THIRD_PARTY_APP')->amount_cents]);
        $this->assertSame(2003, (int) $get(3, 'DISTRIBUTION')->amount_cents);
        $this->assertSame($rulesBefore, DB::table('commission_rules')->count()); // 不改规则表
        $this->assertSame('官方收费官网主题 / 区块', CommissionService::presentItem($get(1, 'OFFICIAL_SITE_THEME'))['revenue_type_name']);
        $this->identityOk();
    }
}
