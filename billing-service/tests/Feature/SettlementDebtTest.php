<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 伙伴欠款四级追偿（product/15 MH6；M2 §5.4）：① 抵后续结算 → ② 扣保证金（双人）→ ③ 反向结算单（应付平台款）→ ④ 逾期通知 partner-service，
 * 顺序不能跳（先扣保证金才能出反向结算单），收到付款双人确认后结清；对账恒等式（PLATFORM_PARTNER_PAYABLE）。
 */
class SettlementDebtTest extends TestCase
{
    use MarketHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.partner.service_url' => 'http://partner.test', 'billing.partner.internal_token' => 'pt', 'billing.settlement.min_payout_cents' => 0]);
        Http::fake(['*' => Http::response(['code' => 'OK', 'data' => ['subject_id' => 501]])]);
    }

    private function item(string $orderNo, int $basis, array $extra = []): array
    {
        return array_merge(['order_no' => $orderNo, 'line_no' => 2, 'partner_subject_id' => 501, 'partner_company_id' => 7, 'basis_cents' => $basis,
            'commission_bp' => 2000, 'settle_due_at' => now()->subDay()->toIso8601String()], $extra);
    }

    private function generate(string $date): array
    {
        return $this->postJson('/api/v1/billing/admin/settlements/generate', ['date' => $date, 'partner_subject_id' => 501, 'force' => true, 'dry_run' => false], $this->admin())
            ->assertOk()->json('data.results');
    }

    /** 已结的一期 + 退款冲回 → 下一期为负 → 欠款 */
    private function makeDebt(string $mno, int $reverse): object
    {
        $no = $this->paidMarketOrder(5, $mno);
        $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => [$this->item($no, 7000)]], $this->mh())->assertOk();
        $this->generate('2027-01-05');
        DB::table('partner_statements')->update(['status' => 'PAID', 'paid_cents' => DB::raw('payable_cents'), 'paid_at' => now()]);
        DB::table('partner_settlement_items')->update(['status' => 'SETTLED']);
        $this->postJson('/api/v1/internal/billing/settlement-items/reverse', ['order_no' => $no, 'line_no' => 2, 'basis_cents' => $reverse, 'idempotency_key' => 'rv-'.$mno], $this->mh())->assertOk();
        $r = $this->generate('2027-02-05');
        $this->assertSame('NETTED', $r[0]['status']);

        return DB::table('partner_debts')->orderByDesc('id')->first();
    }

    private function deposit(int $cid, int $amount): void
    {
        $this->fund($cid, $amount);
        $no = $this->postJson('/api/v1/internal/billing/orders', [
            'company_id' => $cid, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'DEPOSIT', 'amount_cents' => $amount, 'idempotency_key' => 'dep-'.$cid.'-'.uniqid(),
        ], $this->internal(0, 'partner-service'))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw($cid))->assertOk();
    }

    public function test_debt_nets_against_next_statement(): void
    {
        $d = $this->makeDebt('MO-D1', 7000); // 冲回 7000 → 负 5600
        $this->assertSame([5600, 'NETTING', 'REFUND'], [(int) $d->amount_cents, $d->stage, $d->source]);
        $this->getJson('/api/v1/internal/billing/partners/501/receivable-summary', $this->mh())->assertOk()->assertJsonPath('data.debt_cents', 5600)
            ->assertJsonPath('data.net_receivable_cents', -5600);
        // 下一期有 4000 货款（3200 净额）→ 全部抵欠款，单子 NETTED；剩 2400
        $no = $this->paidMarketOrder(5, 'MO-D1b');
        $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => [$this->item($no, 4000)]], $this->mh())->assertOk();
        $r = $this->generate('2027-03-05');
        $this->assertSame(['NETTED', 3200], [$r[0]['status'], $r[0]['debt_offset_cents']]);
        $d = DB::table('partner_debts')->where('id', $d->id)->first();
        $this->assertSame([3200, 'NETTING', 1], [(int) $d->recovered_cents, $d->stage, (int) $d->netting_cycles]);
        $this->getJson('/api/v1/billing/partner/debts', $this->gw(7))->assertOk()->assertJsonPath('data.items.0.remaining_cents', 2400);
        $this->assertSame([], app(Reconciler::class)->checkSettlement());
    }

    public function test_four_level_recovery_order_and_dual_review(): void
    {
        $this->deposit(7, 100000);
        $d = $this->makeDebt('MO-D2', 7000);
        // ② 还没到扣保证金阶段：不能扣、不能出反向单
        $this->postJson("/api/v1/billing/admin/settlements/debts/{$d->id}/deduct-deposit", [], $this->admin())->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
        $this->postJson("/api/v1/billing/admin/settlements/debts/{$d->id}/receivable", [], $this->admin())->assertStatus(409);
        // 抵够 2 期且满 30 天 → DEPOSIT_DUE（每天的 billing:settlement）
        DB::table('partner_debts')->where('id', $d->id)->update(['netting_cycles' => 2, 'created_at' => now()->subDays(31)]);
        $this->artisan('billing:settlement')->assertExitCode(0);
        $this->assertSame('DEPOSIT_DUE', DB::table('partner_debts')->where('id', $d->id)->value('stage'));
        $this->assertDatabaseHas('alerts', ['type' => 'PARTNER_DEBT_DEPOSIT_DUE']);
        // ③ 有保证金时不能跳过 ②
        $this->postJson("/api/v1/billing/admin/settlements/debts/{$d->id}/receivable", [], $this->admin())->assertStatus(409)->assertJsonPath('code', 'DEPOSIT_FIRST');
        // ② 扣保证金（双人）
        $op = $this->postJson("/api/v1/billing/admin/settlements/debts/{$d->id}/deduct-deposit", ['note' => '欠款'], $this->admin(900))->assertOk()
            ->assertJsonPath('data.amount_cents', 5600)->json('data.op_no');
        $this->postJson("/api/v1/billing/admin/settlements/debts/{$d->id}/deduct-deposit", [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUPLICATE');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->assertSame(100000 - 5600, (int) DB::table('typed_wallets')->where('company_id', 7)->where('wallet_code', 'DEPOSIT')->value('available_cents'));
        $this->assertSame('CLEARED', DB::table('partner_debts')->where('id', $d->id)->value('stage'));
        $this->assertSame([], app(Reconciler::class)->checkSettlement());
        $this->assertSame([], app(Reconciler::class)->checkCompany(7));
    }

    public function test_receivable_overdue_event_and_received(): void
    {
        config(['billing.partner.callback_url' => 'http://partner.test/cb']);
        $d = $this->makeDebt('MO-D3', 7000);
        DB::table('partner_debts')->where('id', $d->id)->update(['stage' => 'DEPOSIT_DUE']); // 保证金为 0：可直接出反向单
        $st = $this->postJson("/api/v1/billing/admin/settlements/debts/{$d->id}/receivable", [], $this->admin())->assertOk()
            ->assertJsonPath('data.status', 'RECEIVABLE_ISSUED')->assertJsonPath('data.payable_cents', 5600)->assertJsonPath('data.direction', 'RECEIVABLE');
        $sid = $st->json('data.id');
        // 宽限期过了 → OVERDUE + 通知 partner-service
        DB::table('partner_debts')->where('id', $d->id)->update(['due_at' => now()->subDay()]);
        $this->artisan('billing:settlement')->assertExitCode(0);
        $this->assertSame('OVERDUE', DB::table('partner_debts')->where('id', $d->id)->value('stage'));
        $this->assertSame('OVERDUE', DB::table('partner_statements')->where('id', $sid)->value('status'));
        Http::assertSent(fn ($req) => str_ends_with($req->url(), '/api/v1/internal/partner/events') && $req['type'] === 'billing.partner_debt.overdue'
            && $req['payload']['partner_subject_id'] === 501 && $req->hasHeader('X-Partner-Internal-Token', 'pt'));
        $this->getJson('/api/v1/internal/billing/partners/501/receivable-summary', $this->internal(0, 'partner-service'))->assertOk()->assertJsonPath('data.has_overdue_debt', true);
        // 收到付款：双人
        $this->postJson("/api/v1/billing/admin/settlements/{$sid}/receivable-received", ['amount_cents' => 9999, 'bank_serial_no' => 'B9'], $this->admin(900))->assertStatus(422);
        $op = $this->postJson("/api/v1/billing/admin/settlements/{$sid}/receivable-received", ['amount_cents' => 5600, 'bank_serial_no' => 'B9'], $this->admin(900))->assertOk()->json('data.op_no');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(900))->assertStatus(409);
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame('CLEARED', DB::table('partner_debts')->where('id', $d->id)->value('stage'));
        $this->assertSame('PAID', DB::table('partner_statements')->where('id', $sid)->value('status'));
        $this->assertDatabaseHas('market_outbox', ['event_key' => 'billing.partner_debt.cleared:'.$d->debt_no]);
        $this->getJson('/api/v1/billing/admin/settlements/debts?stage=CLEARED', $this->admin())->assertOk()->assertJsonPath('data.items.0.debt_no', $d->debt_no);
        $this->assertSame([], app(Reconciler::class)->checkSettlement());
    }
}
