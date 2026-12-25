<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 财务手工退款：原因码和凭证 */
class RefundGroundsTest extends TestCase
{
    use MarketHelpers;

    private function ask(array $in = [])
    {
        return $this->postJson('/api/v1/billing/admin/refunds', $in + ['company_id' => 5, 'amount_cents' => 100, 'reason' => '客户要退余额'], $this->admin(900));
    }

    public function test_reason_and_evidence(): void
    {
        $this->fund(5, 1000);
        $cash = fn () => (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents');
        $before = $cash();
        $this->ask(['reason_code' => 'NOPE', 'evidence_note' => 'x'])->assertJsonPath('code', 'REFUND_REASON_INVALID');
        $this->ask(['reason_code' => 'BALANCE_WITHDRAW'])->assertJsonPath('code', 'REFUND_EVIDENCE_REQUIRED');
        $this->ask(['reason_code' => 'BALANCE_WITHDRAW', 'evidence_note' => '   '])->assertJsonPath('code', 'REFUND_EVIDENCE_REQUIRED');
        $this->ask(['reason_code' => 'OTHER', 'evidence_note' => '工单 1'])->assertJsonPath('code', 'REFUND_REASON_TOO_SHORT');
        $this->assertSame([0, $before], [DB::table('refunds')->count(), $cash()]);
        $this->ask(['reason_code' => 'BALANCE_WITHDRAW', 'evidence_note' => '工单 12'])->assertOk()->assertJsonPath('data.reason_code', 'BALANCE_WITHDRAW')->assertJsonPath('data.evidence_note', '工单 12');
        $this->ask()->assertOk()->assertJsonPath('data.reason_code', null); // 旧页面照常能用
        config(['billing.refund_reason_required' => true]);
        $this->ask()->assertStatus(422)->assertJsonPath('code', 'REFUND_REASON_REQUIRED');
        $this->assertSame(2, DB::table('refunds')->count());
    }
}
