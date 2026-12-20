<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Jdy2\OpsClient\SameStaff;
use Tests\TestCase;

/** S13-2：所有双人操作按「是不是同一位员工」判，不是按账号编号。900 和 901 是同一位员工的两个账号，902 是另一个人。 */
class S13DualReviewTest extends TestCase
{
    use MarketHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        SameStaff::useMap([900 => 7, 901 => 7, 902 => 8]);
    }

    protected function tearDown(): void
    {
        SameStaff::useMap(null);
        parent::tearDown();
    }

    private function pt(): array
    {
        return $this->internal(0, 'partner-service');
    }

    private function deposit(int $cid, int $amount): void
    {
        $this->fund($cid, $amount);
        $no = $this->postJson('/api/v1/internal/billing/orders', ['company_id' => $cid, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'DEPOSIT', 'amount_cents' => $amount, 'idempotency_key' => 's13dep-'.$cid], $this->pt())->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw($cid))->assertOk();
    }

    public function test_settlement_op_needs_another_staff(): void
    {
        $op = $this->postJson('/api/v1/billing/admin/settlements/adjustments', ['partner_subject_id' => 501, 'amount_cents' => -200, 'reason' => '扣回'], $this->admin(900))->assertOk()->json('data.op_no');
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame('PENDING', DB::table('settlement_ops')->where('op_no', $op)->value('status'));
        $this->postJson("/api/v1/billing/admin/settlements/ops/{$op}/approve", [], $this->admin(902))->assertOk()->assertJsonPath('data.status', 'APPROVED');
    }

    public function test_market_refund_needs_another_staff(): void
    {
        $no = $this->paidMarketOrder(5, 'S13-1');
        $body = fn (array $x) => ['lines' => [['line_no' => 1, 'amount_cents' => 1000]], 'reason' => 'r', 'operator_id' => 900] + $x;
        // market 侧直接带审批人：同一员工的另一个账号不算数
        $this->postJson("/api/v1/internal/billing/market/orders/{$no}/refunds", $body(['idempotency_key' => 's13-a', 'approver_id' => 901]), $this->mh())->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        // billing 侧审批
        $rn = $this->postJson("/api/v1/internal/billing/market/orders/{$no}/refunds", $body(['idempotency_key' => 's13-b']), $this->mh())->assertOk()->json('data.refund_no');
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rn}/approve", [], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rn}/approve", [], $this->admin(902))->assertOk();
        $this->assertSame(1000, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
    }

    public function test_commission_statement_second_review_needs_another_staff(): void
    {
        $id = DB::table('commission_statements')->insertGetId(['statement_no' => 'CS-S13', 'subject_id' => 501, 'partner_company_id' => 7, 'period' => '2026-11', 'live_key' => 1, 'cutoff_at' => now(),
            'item_count' => 1, 'accrual_cents' => 500, 'net_cents' => 500, 'payable_cents' => 500, 'status' => 'GENERATED', 'created_at' => now(), 'updated_at' => now()]);
        $this->postJson("/api/v1/billing/admin/commission/statements/{$id}/approve", [], $this->admin(900))->assertOk()->assertJsonPath('data.status', 'FIRST_APPROVED');
        $this->postJson("/api/v1/billing/admin/commission/statements/{$id}/approve", [], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->assertSame('FIRST_APPROVED', DB::table('commission_statements')->where('id', $id)->value('status'));
        $this->assertSame(0, DB::table('typed_wallets')->where('company_id', 7)->where('available_cents', '>', 0)->count());
        $this->postJson("/api/v1/billing/admin/commission/statements/{$id}/approve", [], $this->admin(902))->assertOk()->assertJsonPath('data.status', 'CREDITED');
    }

    public function test_penalty_and_wallet_deduct_need_another_staff(): void
    {
        $this->deposit(31, 100000);
        $p = fn (int $ap, string $k) => $this->postJson('/api/v1/internal/billing/penalties', ['company_id' => 31, 'amount_cents' => 100, 'reason' => 'x', 'operator_id' => 900, 'approver_id' => $ap, 'idempotency_key' => $k], $this->pt());
        $p(901, 's13-p1')->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $no = $p(902, 's13-p2')->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/internal/billing/penalties/{$no}/execute", [], $this->pt())->assertOk();
        $rv = fn (int $ap) => $this->postJson("/api/v1/internal/billing/penalties/{$no}/reverse", ['operator_id' => 900, 'approver_id' => $ap, 'reason' => 'x', 'idempotency_key' => 's13-r'.$ap], $this->pt());
        $rv(901)->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $rv(902)->assertOk();
        $d = fn (int $ap) => $this->postJson('/api/v1/internal/billing/typed-wallets/deduct', ['company_id' => 31, 'wallet_code' => 'DEPOSIT', 'amount_cents' => 1, 'from' => 'AVAILABLE', 'operator_id' => 900, 'approver_id' => $ap, 'reason' => 'x', 'idempotency_key' => 's13-d'.$ap], $this->pt());
        $d(901)->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $d(902)->assertOk();
    }
}
