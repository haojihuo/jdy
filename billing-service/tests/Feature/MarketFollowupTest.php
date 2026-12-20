<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 总控追加（MA 交付后）：finance-check、伙伴主体 id = 1 不与自营冲突（owner_type 显式）、K5 先行赔付追偿顺序
 * （后两期结算抵减 → 扣保证金 → 记欠款 → 违约账单）。
 */
class MarketFollowupTest extends TestCase
{
    use MarketHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.partner.service_url' => 'http://partner.test', 'billing.partner.internal_token' => 'pt', 'billing.settlement.min_payout_cents' => 0]);
        Http::fake(['*' => Http::response(['code' => 'OK'])]);
    }

    public function test_finance_check_follows_fee_center_rule(): void
    {
        $this->putJson('/api/v1/billing/settings', ['finance_admins' => [['user_id' => 22]]], $this->gw(5))->assertOk();
        $q = fn (array $p) => $this->getJson('/api/v1/internal/billing/market/finance-check?'.http_build_query(['company_id' => 5] + $p), $this->mh());
        $q(['user_id' => 10, 'role' => 'super_admin'])->assertOk()->assertJsonPath('data.finance', true);
        $q(['user_id' => 22, 'role' => 'admin'])->assertOk()->assertJsonPath('data.finance', true)->assertJsonPath('data.finance_admin', true);
        $q(['user_id' => 22, 'role' => 'member'])->assertOk()->assertJsonPath('data.finance', false);
        $q(['user_id' => 23, 'role' => 'admin'])->assertOk()->assertJsonPath('data.finance', false);
        $q(['user_id' => 22])->assertOk()->assertJsonPath('data.finance', true)->assertJsonPath('data.role_checked', false);
        $q(['user_id' => 10])->assertOk()->assertJsonPath('data.finance', false);
        $this->getJson('/api/v1/internal/billing/market/finance-check?company_id=5&user_id=10', $this->internal(5))->assertStatus(403);
    }

    public function test_partner_subject_one_is_not_self_operated(): void
    {
        $this->fund(5, 10000);
        $no = $this->marketOrder(5, 'MO-ONE', 10000, [
            ['line_no' => 1, 'alloc_cents' => 3000, 'owner_type' => 'PLATFORM'],
            ['line_no' => 2, 'alloc_cents' => 7000, 'owner_type' => 'PARTNER', 'owner_partner_id' => 1, 'partner_company_id' => 7],
        ])->assertOk()->assertJsonPath('data.market_lines.0.owner_type', 'PLATFORM')->assertJsonPath('data.market_lines.0.owner_partner_id', null)
            ->assertJsonPath('data.market_lines.1.owner_partner_id', 1)->json('data.order_no');
        $this->assertSame([0, 7000], [(int) $this->line($no, 1)->settle_basis_cents, (int) $this->line($no, 2)->settle_basis_cents]);
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk();
        $item = ['order_no' => $no, 'partner_subject_id' => 1, 'basis_cents' => 1000, 'settle_due_at' => now()->toIso8601String()];
        $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => [$item + ['line_no' => 2]]], $this->mh())->assertOk()->assertJsonPath('data.items.0.partner_subject_id', 1);
        // 自营行不能推结算明细
        $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => [$item + ['line_no' => 1]]], $this->mh())->assertStatus(422)->assertJsonPath('code', 'LINE_OWNER_MISMATCH');
        $this->marketOrder(5, 'MO-ONE2', 100, [['alloc_cents' => 100, 'owner_type' => 'PARTNER']])->assertStatus(422);
        $this->marketOrder(5, 'MO-ONE3', 100, [['alloc_cents' => 100, 'owner_type' => 'BOGUS']])->assertStatus(422);
    }

    public function test_compensation_recovery_order_through_penalty(): void
    {
        $no = $this->paidMarketOrder(5, 'MO-K5');
        $body = ['order_no' => 'MO-K5', 'line_no' => 2, 'amount_cents' => 3000, 'idempotency_key' => 'k5-1', 'compensation_no' => 'CP1'];
        $this->postJson('/api/v1/internal/billing/settlement-items/compensation-recover', ['line_no' => 1] + $body, $this->mh())->assertStatus(422);
        $this->postJson('/api/v1/internal/billing/settlement-items/compensation-recover', ['amount_cents' => 7001] + $body, $this->mh())->assertStatus(409)->assertJsonPath('code', 'COMPENSATION_EXCEEDS_PAID');
        $r = $this->postJson('/api/v1/internal/billing/settlement-items/reverse', $body + ['recover_mode' => 'COMPENSATION'], $this->mh())->assertOk()
            ->assertJsonPath('data.duplicate', false)->assertJsonPath('data.debt.source', 'COMPENSATION')->assertJsonPath('data.debt.stage', 'NETTING')
            ->assertJsonPath('data.debt.partner_subject_id', 501)->assertJsonPath('data.debt.ref_no', 'CP1');
        $this->postJson('/api/v1/internal/billing/settlement-items/compensation-recover', $body, $this->mh())->assertOk()->assertJsonPath('data.duplicate', true);
        $this->postJson('/api/v1/internal/billing/settlement-items/compensation-recover', ['amount_cents' => 1] + $body, $this->mh())->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $debtId = $r->json('data.debt.id');

        // ① 后续结算抵减：下一期 1000 货款（800 净额）全部抵掉
        $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => [['order_no' => $no, 'line_no' => 2, 'partner_subject_id' => 501, 'basis_cents' => 1000,
            'commission_bp' => 2000, 'settle_due_at' => now()->toIso8601String()]]], $this->mh())->assertOk();
        $this->postJson('/api/v1/billing/admin/settlements/generate', ['date' => '2027-01-05', 'partner_subject_id' => 501, 'force' => true, 'dry_run' => false], $this->admin())->assertOk()
            ->assertJsonPath('data.results.0.debt_offset_cents', 800);
        // 没逾期不能转违约账单
        $this->postJson("/api/v1/billing/admin/settlements/debts/{$debtId}/to-penalty", [], $this->admin())->assertStatus(409);
        // ② 抵满 2 期且满 30 天 → 扣保证金阶段；保证金为 0 → ③ 出反向结算单 → 逾期
        DB::table('partner_debts')->where('id', $debtId)->update(['netting_cycles' => 2, 'created_at' => now()->subDays(31)]);
        $this->artisan('billing:settlement')->assertExitCode(0);
        $this->assertSame('DEPOSIT_DUE', DB::table('partner_debts')->where('id', $debtId)->value('stage'));
        $sid = $this->postJson("/api/v1/billing/admin/settlements/debts/{$debtId}/receivable", [], $this->admin())->assertOk()->assertJsonPath('data.payable_cents', 2200)->json('data.id');
        DB::table('partner_debts')->where('id', $debtId)->update(['due_at' => now()->subDay()]);
        $this->artisan('billing:settlement')->assertExitCode(0);
        $this->assertSame('OVERDUE', DB::table('partner_debts')->where('id', $debtId)->value('stage'));
        // ④ 转违约账单：双人
        $op = $this->postJson("/api/v1/billing/admin/settlements/debts/{$debtId}/to-penalty", [], $this->admin(900))->assertOk()->assertJsonPath('data.amount_cents', 2200)->json('data.op_no');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(901))->assertOk();
        $d = DB::table('partner_debts')->where('id', $debtId)->first();
        $this->assertSame('PENALTY_ISSUED', $d->stage);
        $pen = DB::table('orders')->where('order_no', $d->penalty_no)->first();
        $this->assertSame(['PENALTY', 7, 2200, 'partner_debt', $d->debt_no], [$pen->type, (int) $pen->company_id, (int) $pen->payable_cents, $pen->ref_type, $pen->ref_id]);
        $this->assertSame('CONVERTED', DB::table('partner_statements')->where('id', $sid)->value('status'));
        $this->assertDatabaseHas('market_outbox', ['event_key' => 'billing.partner_debt.to_penalty:'.$d->debt_no.':'.$d->penalty_no]);
        $this->getJson('/api/v1/internal/billing/partners/501/receivable-summary', $this->mh())->assertOk()->assertJsonPath('data.debt_cents', 0);
        $this->assertSame([], app(Reconciler::class)->checkSettlement());
    }
}
