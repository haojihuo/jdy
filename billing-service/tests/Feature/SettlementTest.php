<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 经销制结算（product/15 MH6 / MH7 / MH10；M2 §5）：明细写入（幂等、行主人、不超结、撮合开关）、售后冻结、出单（预览 / 强制 / 幂等 / 起付额滚存）、
 * 伙伴确认 / 异议 / 开票、平台验票、抵销转预存款、付款双人、关闭、非法状态迁移、退款冲回（未出单原地减、已结补负数行）、对账恒等式。
 */
class SettlementTest extends TestCase
{
    use MarketHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['billing.partner.service_url' => 'http://partner.test', 'billing.partner.internal_token' => 'pt']);
        Http::fake([
            'partner.test/api/v1/internal/partner/market/seller-context*' => function ($req) {
                parse_str((string) parse_url($req->url(), PHP_URL_QUERY), $q);

                return (int) ($q['company_id'] ?? 0) === 7
                    ? Http::response(['code' => 'OK', 'data' => ['subject_id' => 501, 'company_id' => 7]])
                    : Http::response(['code' => 'NOT_A_PARTNER'], 404);
            },
            '*' => Http::response(['code' => 'OK']),
        ]);
    }

    private function item(string $orderNo, int $basis, array $extra = []): array
    {
        return array_merge(['order_no' => $orderNo, 'line_no' => 2, 'partner_subject_id' => 501, 'partner_company_id' => 7, 'basis_cents' => $basis,
            'commission_bp' => 2000, 'settle_due_at' => now()->subDay()->toIso8601String()], $extra);
    }

    private function ingest(array $items): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => $items], $this->mh());
    }

    private function generate(string $date = 'now'): array
    {
        return $this->postJson('/api/v1/billing/admin/settlements/generate', ['date' => now()->modify($date)->toDateString(), 'partner_subject_id' => 501, 'force' => true, 'dry_run' => false], $this->admin())
            ->assertOk()->json('data.results');
    }

    private function pt(): array
    {
        return $this->gw(7, 71);
    }

    private function settled(): void
    {
        $this->assertSame([], app(Reconciler::class)->checkSettlement());
    }

    public function test_ingest_rules(): void
    {
        $no = $this->paidMarketOrder(5, 'MO-S1');
        $r = $this->ingest([$this->item($no, 4000, ['milestone_no' => 1])])->assertOk()->assertJsonPath('data.items.0.status', 'DUE')
            ->assertJsonPath('data.items.0.commission_cents', 800)->assertJsonPath('data.items.0.amount_cents', 3200)->assertJsonPath('data.items.0.duplicate', false);
        $this->ingest([$this->item($no, 4000, ['milestone_no' => 1])])->assertOk()->assertJsonPath('data.items.0.duplicate', true);
        $this->ingest([$this->item($no, 3999, ['milestone_no' => 1])])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        // 行主人不对、自营、超结、类型不对、撮合开关
        $this->ingest([$this->item($no, 100, ['partner_subject_id' => 502])])->assertStatus(422)->assertJsonPath('code', 'LINE_OWNER_MISMATCH');
        $this->ingest([$this->item($no, 100, ['partner_subject_id' => 1])])->assertStatus(422);
        $this->ingest([$this->item($no, 3001, ['milestone_no' => 2])])->assertStatus(409)->assertJsonPath('code', 'SETTLE_EXCEEDS_BASIS');
        $this->ingest([$this->item($no, 100, ['milestone_no' => 3, 'item_type' => 'ADJUST'])])->assertStatus(422);
        $this->ingest([['partner_subject_id' => 501, 'basis_cents' => 100, 'settle_mode' => 'MARKETPLACE', 'settle_due_at' => now()->toIso8601String()]])
            ->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED');
        // 未到期的是 PENDING；售后冻结 / 解冻
        $this->ingest([$this->item($no, 3000, ['milestone_no' => 2, 'settle_due_at' => now()->addDays(3)->toIso8601String(), 'line_final' => true])])->assertOk()
            ->assertJsonPath('data.items.0.status', 'PENDING');
        $this->postJson('/api/v1/internal/billing/settlement-items/hold', ['order_no' => 'MO-S1', 'hold_ref' => 'AS-9'], $this->mh())->assertOk()->assertJsonPath('data.held', 2);
        $this->postJson('/api/v1/internal/billing/settlement-items/release', ['order_no' => 'MO-S1', 'hold_ref' => 'OTHER'], $this->mh())->assertOk()->assertJsonPath('data.released', 0);
        $this->postJson('/api/v1/internal/billing/settlement-items/release', ['order_no' => 'MO-S1', 'hold_ref' => 'AS-9'], $this->mh())->assertOk()->assertJsonPath('data.released', 2);
        $this->assertSame(['DUE', 'PENDING'], DB::table('partner_settlement_items')->orderBy('id')->pluck('status')->all());
        $this->getJson('/api/v1/internal/billing/partners/501/receivable-summary', $this->mh())->assertOk()
            ->assertJsonPath('data.due_cents', 3200)->assertJsonPath('data.pending_cents', 2400)->assertJsonPath('data.unsettled_cents', 5600);
        $this->settled();
    }

    public function test_statement_full_lifecycle_with_offset_and_dual_pay(): void
    {
        $no = $this->paidMarketOrder(5, 'MO-S2');
        $this->ingest([$this->item($no, 7000, ['line_final' => true])])->assertOk();
        // 预览不写
        $this->postJson('/api/v1/billing/admin/settlements/generate', ['partner_subject_id' => 501, 'force' => true], $this->admin())->assertOk()->assertJsonPath('data.dry_run', true);
        $this->assertSame(0, DB::table('partner_statements')->count());
        // 不强制、不到起付额：滚存
        config(['billing.settlement.min_payout_cents' => 10000]);
        $this->postJson('/api/v1/billing/admin/settlements/generate', ['date' => '2027-01-05', 'dry_run' => false], $this->admin())->assertOk()
            ->assertJsonPath('data.results.0.carried_cents', 5600);
        $this->assertSame(0, DB::table('partner_statements')->count());
        $res = $this->generate();
        $this->assertSame('GENERATED', $res[0]['status']);
        $this->assertSame(5600, $res[0]['payable_cents']);
        $this->assertSame([], $this->generate()); // 同一期重跑不重复出
        $id = (int) DB::table('partner_statements')->value('id');

        // 伙伴端：身份由 seller-context 推导；非伙伴 403
        $this->getJson('/api/v1/billing/partner/statements', $this->gw(8))->assertStatus(403)->assertJsonPath('code', 'NOT_A_PARTNER');
        $this->getJson('/api/v1/billing/partner/statements', $this->pt())->assertOk()->assertJsonPath('data.items.0.id', $id);
        $this->getJson("/api/v1/billing/partner/statements/{$id}", $this->pt())->assertOk()->assertJsonCount(1, 'data.items');
        $this->getJson('/api/v1/billing/partner/settlement-summary', $this->pt())->assertOk()->assertJsonPath('data.in_statement_unpaid_cents', 5600);
        // 非法迁移
        $this->postJson("/api/v1/billing/partner/statements/{$id}/invoice", ['invoice_no' => 'F1', 'amount_cents' => 5600], $this->pt())->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
        $this->postJson("/api/v1/billing/admin/settlements/{$id}/pay-request", [], $this->admin())->assertStatus(409);
        $this->postJson("/api/v1/billing/admin/settlements/{$id}/verify-invoice", ['approve' => true], $this->admin())->assertStatus(409);
        $this->postJson("/api/v1/billing/admin/settlements/{$id}/close", [], $this->admin())->assertStatus(409);

        $this->postJson("/api/v1/billing/partner/statements/{$id}/confirm", [], $this->pt())->assertOk()->assertJsonPath('data.status', 'AWAITING_INVOICE');
        $this->postJson("/api/v1/billing/partner/statements/{$id}/confirm", [], $this->pt())->assertStatus(409);
        $this->postJson("/api/v1/billing/partner/statements/{$id}/invoice", ['invoice_no' => 'F1', 'amount_cents' => 5000], $this->pt())->assertStatus(422)->assertJsonPath('code', 'INVOICE_AMOUNT_MISMATCH');
        $this->postJson("/api/v1/billing/partner/statements/{$id}/invoice", ['invoice_no' => 'F1', 'amount_cents' => 5600, 'tax_rate_bp' => 600], $this->pt())->assertOk()->assertJsonPath('data.status', 'INVOICE_SUBMITTED');
        $this->postJson("/api/v1/billing/admin/settlements/{$id}/verify-invoice", ['approve' => false, 'note' => '抬头错'], $this->admin())->assertOk()->assertJsonPath('data.status', 'AWAITING_INVOICE');
        $this->postJson("/api/v1/billing/partner/statements/{$id}/invoice", ['invoice_no' => 'F2', 'amount_cents' => 5600], $this->pt())->assertOk();
        // 验票前不能抵销
        $this->postJson("/api/v1/billing/partner/statements/{$id}/offset", ['amount_cents' => 1000, 'wallet_code' => 'PREPAID', 'idempotency_key' => 'o1'], $this->pt())->assertStatus(409);
        $this->postJson("/api/v1/billing/admin/settlements/{$id}/verify-invoice", ['approve' => true], $this->admin())->assertOk()->assertJsonPath('data.status', 'INVOICE_VERIFIED');

        // 抵销转预存款（幂等）；不允许的钱包 422；超额 409
        $this->postJson("/api/v1/billing/partner/statements/{$id}/offset", ['amount_cents' => 1000, 'wallet_code' => 'CASH', 'idempotency_key' => 'o0'], $this->pt())->assertStatus(422);
        $this->postJson("/api/v1/billing/partner/statements/{$id}/offset", ['amount_cents' => 1000, 'wallet_code' => 'PREPAID', 'idempotency_key' => 'o1'], $this->pt())->assertOk()
            ->assertJsonPath('data.wallet_offset_cents', 1000)->assertJsonPath('data.left_cents', 4600);
        $this->postJson("/api/v1/billing/partner/statements/{$id}/offset", ['amount_cents' => 1000, 'wallet_code' => 'PREPAID', 'idempotency_key' => 'o1'], $this->pt())->assertOk()
            ->assertJsonPath('data.wallet_offset_cents', 1000);
        $this->postJson("/api/v1/billing/partner/statements/{$id}/offset", ['amount_cents' => 4601, 'wallet_code' => 'PREPAID', 'idempotency_key' => 'o2'], $this->pt())->assertStatus(409)->assertJsonPath('code', 'OFFSET_EXCEEDS_PAYABLE');
        $this->assertSame(1000, (int) DB::table('typed_wallets')->where('company_id', 7)->where('wallet_code', 'PREPAID')->value('available_cents'));

        // 付款：发起 → 同一人批 409 → 没流水号 422 → 另一人批 PAID
        $op = $this->postJson("/api/v1/billing/admin/settlements/{$id}/pay-request", [], $this->admin(900))->assertOk()->assertJsonPath('data.amount_cents', 4600)->json('data.op_no');
        $this->assertSame('PAY_PENDING_APPROVAL', DB::table('partner_statements')->where('id', $id)->value('status'));
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", ['bank_serial_no' => 'B1'], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(901))->assertStatus(422)->assertJsonPath('code', 'BANK_SERIAL_REQUIRED');
        $this->getJson('/api/v1/billing/admin/settlements/ops?status=PENDING', $this->admin())->assertOk()->assertJsonPath('data.items.0.op_no', $op);
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", ['bank_serial_no' => 'B1'], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $st = DB::table('partner_statements')->where('id', $id)->first();
        $this->assertSame(['PAID', 4600, 'B1'], [$st->status, (int) $st->paid_cents, $st->bank_serial_no]);
        $this->assertSame('SETTLED', DB::table('partner_settlement_items')->value('status'));
        $this->postJson("/api/v1/billing/admin/settlements/{$id}/close", [], $this->admin())->assertOk()->assertJsonPath('data.status', 'CLOSED');
        $this->assertDatabaseHas('audit_logs', ['action' => 'settlement.op.approve']);
        $this->settled();
        $this->assertSame([], app(Reconciler::class)->checkCompany(7));

        // 已结后退款冲回：补一条负数行进下一期；恒等式仍成立
        $rev = $this->postJson('/api/v1/internal/billing/settlement-items/reverse', ['order_no' => 'MO-S2', 'line_no' => 2, 'basis_cents' => 3500, 'idempotency_key' => 'rv-1', 'refund_no' => 'MR1'], $this->mh())
            ->assertOk()->assertJsonPath('data.detail.0.action', 'NEGATIVE_NEXT_CYCLE');
        $this->postJson('/api/v1/internal/billing/settlement-items/reverse', ['order_no' => 'MO-S2', 'line_no' => 2, 'basis_cents' => 3500, 'idempotency_key' => 'rv-1'], $this->mh())
            ->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('data.reversal_no', $rev->json('data.reversal_no'));
        $this->postJson('/api/v1/internal/billing/settlement-items/reverse', ['order_no' => 'MO-S2', 'line_no' => 2, 'basis_cents' => 3501, 'idempotency_key' => 'rv-2'], $this->mh())
            ->assertStatus(409)->assertJsonPath('code', 'REVERSAL_EXCEEDS_SETTLED');
        $neg = DB::table('partner_settlement_items')->where('item_type', 'REFUND_REVERSAL')->first();
        $this->assertSame([-3500, -700, -2800, 'DUE'], [(int) $neg->basis_cents, (int) $neg->commission_cents, (int) $neg->amount_cents, $neg->status]);
        $this->settled();
        $this->getJson('/api/v1/billing/admin/settlements/reconcile', $this->admin())->assertOk()->assertJsonPath('data.ok', true);
    }

    public function test_dispute_and_resolution(): void
    {
        $no = $this->paidMarketOrder(5, 'MO-S3');
        $ids = array_column($this->ingest([$this->item($no, 3000, ['milestone_no' => 1]), $this->item($no, 4000, ['milestone_no' => 2])])->assertOk()->json('data.items'), 'id');
        $this->generate();
        $id = (int) DB::table('partner_statements')->value('id');
        $this->postJson("/api/v1/billing/partner/statements/{$id}/dispute", ['item_ids' => [999], 'reason' => 'x'], $this->pt())->assertStatus(422);
        $this->postJson("/api/v1/billing/partner/statements/{$id}/dispute", ['item_ids' => [$ids[0]], 'reason' => '没验收'], $this->pt())->assertOk()
            ->assertJsonPath('data.status', 'PARTIAL_DISPUTED')->assertJsonPath('data.payable_cents', 3200);
        // 未异议的明细不能裁定
        $this->postJson("/api/v1/billing/admin/settlements/items/{$ids[1]}/resolve-dispute", ['outcome' => 'KEEP', 'reason' => 'x'], $this->admin())->assertStatus(409);
        // 裁定为调账：双人
        $op = $this->postJson("/api/v1/billing/admin/settlements/items/{$ids[0]}/resolve-dispute", ['outcome' => 'ADJUST', 'amount_cents' => 1000, 'reason' => '部分验收'], $this->admin(900))
            ->assertOk()->json('data.op_no');
        $this->postJson("/api/v1/billing/admin/settlements/items/{$ids[0]}/resolve-dispute", ['outcome' => 'VOID', 'reason' => 'dup'], $this->admin(900))->assertStatus(409)->assertJsonPath('code', 'DUPLICATE');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(900))->assertStatus(409);
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(901))->assertOk();
        $this->assertSame('VOID', DB::table('partner_settlement_items')->where('id', $ids[0])->value('status'));
        $adj = DB::table('partner_settlement_items')->where('item_type', 'ADJUST')->first();
        $this->assertSame([1000, 'DUE', $ids[0]], [(int) $adj->amount_cents, $adj->status, (int) $adj->parent_item_id]);
        // 自动确认（确认期过了）
        DB::table('partner_statements')->where('id', $id)->update(['confirm_due_at' => now()->subMinute()]);
        $this->artisan('billing:settlement')->assertExitCode(0);
        $this->assertSame('AWAITING_INVOICE', DB::table('partner_statements')->where('id', $id)->value('status'));
        // 驳回操作单
        $op2 = $this->postJson('/api/v1/billing/admin/settlements/adjustments', ['partner_subject_id' => 501, 'amount_cents' => -200, 'reason' => '扣回'], $this->admin(900))->assertOk()->json('data.op_no');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op2}/reject", ['note' => '不对'], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op2}/approve", [], $this->admin(902))->assertStatus(409);
        $this->settled();
        $this->getJson('/api/v1/billing/admin/settlements?partner_subject_id=501', $this->admin())->assertOk()->assertJsonPath('data.total', 1);
    }

    public function test_reversal_before_statement_reduces_in_place_and_into_editable_statement(): void
    {
        $no = $this->paidMarketOrder(5, 'MO-S4');
        $this->ingest([$this->item($no, 7000, ['line_final' => true])])->assertOk();
        $this->postJson('/api/v1/internal/billing/settlement-items/reverse', ['order_no' => $no, 'line_no' => 2, 'ratio_bp' => 5000, 'idempotency_key' => 'rv-a'], $this->mh())
            ->assertOk()->assertJsonPath('data.basis_cents', 3500)->assertJsonPath('data.detail.0.action', 'REDUCE');
        $it = DB::table('partner_settlement_items')->first();
        $this->assertSame([3500, 700, 2800], [(int) $it->basis_cents, (int) $it->commission_cents, (int) $it->amount_cents]);
        $this->settled();
        $this->generate();
        $id = (int) DB::table('partner_statements')->value('id');
        $this->postJson('/api/v1/internal/billing/settlement-items/reverse', ['order_no' => $no, 'line_no' => 2, 'basis_cents' => 1000, 'idempotency_key' => 'rv-b'], $this->mh())
            ->assertOk()->assertJsonPath('data.detail.0.action', 'NEGATIVE_IN_STATEMENT');
        $this->assertSame(2000, (int) DB::table('partner_statements')->where('id', $id)->value('payable_cents'));
        $this->settled();
        // 超结的写入被挡住：行已冲回 4500，最多还能写 0
        $this->ingest([$this->item($no, 1, ['milestone_no' => 9])])->assertStatus(409)->assertJsonPath('code', 'SETTLE_EXCEEDS_BASIS');
    }
}
