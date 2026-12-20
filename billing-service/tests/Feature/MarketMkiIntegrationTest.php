<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * MKI 集成核对（总控清单「MS2 遗留：billing 接受 milestone_no 99 与『明细后立即冲回』、推广退款带 lines + approver_id」）。
 * 不改 billing 代码，只用 MS2 实际发出的请求形状把三件事钉住：
 *   1. 服务行按里程碑推明细，终结时推 99 号补齐项（line_final）并紧接着按同额冲回 → 行恒等式成立、Reconciler 无告警；
 *   2. 冲回先命中最新的 99 号明细（原地作废），已推的里程碑明细不受影响；
 *   3. MARKET_PROMO 单（单行、平台自营行）驳回退款带 lines[{line_no:1}] + approver_id（≠ operator_id）→ 直接 REFUNDED。
 */
class MarketMkiIntegrationTest extends TestCase
{
    use MarketHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(['*' => Http::response(['code' => 'OK'])]);
    }

    public function test_service_line_milestone_99_then_immediate_reversal_keeps_identity(): void
    {
        $no = $this->paidMarketOrder(5, 'MO-SVC'); // 行 2：伙伴 501，结算基数 7000
        $basis = (int) $this->line($no, 2)->settle_basis_cents;
        $this->assertGreaterThan(0, $basis);
        $item = fn (int $m, int $cents, bool $final, string $due) => [
            'idempotency_key' => 'MO-SVC:2:501:'.$m.':SALE', 'item_type' => 'SALE', 'order_no' => 'MO-SVC', 'market_order_no' => 'MO-SVC', 'line_no' => 2,
            'partner_subject_id' => 501, 'product_id' => 12, 'basis_cents' => $cents, 'commission_bp' => 2000, 'milestone_no' => $m,
            'discount_bearer' => 'PARTNER', 'retention_flag' => false, 'settle_due_at' => $due, 'settle_mode' => 'RESALE', 'line_final' => $final,
        ];
        $kept = intdiv($basis * 6, 10);
        $rest = $basis - $kept;
        // 里程碑 1 保留 60%（售后期内 PENDING）
        $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => [$item(1, $kept, false, now()->addDays(7)->toIso8601String())]], $this->mh())->assertOk();
        // 终结：99 号补齐项（line_final，立即到期）+ 同额冲回
        $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => [$item(99, $rest, true, now()->toIso8601String())]], $this->mh())
            ->assertOk()->assertJsonPath('data.items.0.duplicate', false);
        $this->postJson('/api/v1/internal/billing/settlement-items/reverse', [
            'order_no' => 'MO-SVC', 'line_no' => 2, 'idempotency_key' => 'rv:svc:WO1:2', 'basis_cents' => $rest, 'reason' => '服务工单 WO1 退款部分冲回',
        ], $this->mh())->assertOk()->assertJsonPath('data.basis_cents', $rest)->assertJsonPath('data.detail.0.action', 'VOID');

        $m99 = DB::table('partner_settlement_items')->where('order_no', $no)->where('milestone_no', 99)->first();
        $m1 = DB::table('partner_settlement_items')->where('order_no', $no)->where('milestone_no', 1)->first();
        $this->assertSame(['VOID', 0], [$m99->status, (int) $m99->basis_cents]);
        $this->assertSame($kept, (int) $m1->basis_cents);
        $this->assertNotNull($this->line($no, 2)->settle_final_at);
        $this->assertSame([], app(Reconciler::class)->checkSettlement());

        // 重放幂等（outbox 重投）
        $this->postJson('/api/v1/internal/billing/settlement-items', ['items' => [$item(99, $rest, true, now()->toIso8601String())]], $this->mh())
            ->assertOk()->assertJsonPath('data.items.0.duplicate', true);
        $this->postJson('/api/v1/internal/billing/settlement-items/reverse', [
            'order_no' => 'MO-SVC', 'line_no' => 2, 'idempotency_key' => 'rv:svc:WO1:2', 'basis_cents' => $rest,
        ], $this->mh())->assertOk()->assertJsonPath('data.duplicate', true);
        $this->assertSame([], app(Reconciler::class)->checkSettlement());
    }

    public function test_promo_reject_refund_with_lines_and_approver(): void
    {
        $this->fund(7, 5000);
        $no = $this->postJson('/api/v1/internal/billing/market/orders', [
            'company_id' => 7, 'type' => 'MARKET_PROMO', 'market_order_no' => 'MP-1', 'idempotency_key' => 'MP-1', 'amount_cents' => 3000, 'title' => '市场推广位',
            'lines' => [['line_no' => 1, 'title' => '首页推广 3 天', 'qty' => 1, 'alloc_cents' => 3000, 'pay_cents' => 3000, 'owner_type' => 'PLATFORM', 'settle_mode' => 'RESALE']],
        ], $this->mh())->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(7))->assertOk()->assertJsonPath('data.status', 'PAID');

        $body = ['idempotency_key' => 'promo:MP-1:reject', 'lines' => [['line_no' => 1, 'amount_cents' => 3000]], 'reason' => '推广驳回：素材不合规',
            'reason_kind' => 'PLATFORM', 'operator_id' => 61];
        // 发起人 = 审批人：拒绝
        $this->postJson("/api/v1/internal/billing/market/orders/{$no}/refunds", $body + ['approver_id' => 61], $this->mh())
            ->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson("/api/v1/internal/billing/market/orders/{$no}/refunds", ['idempotency_key' => 'promo:MP-1:reject2'] + $body + ['approver_id' => 62], $this->mh())
            ->assertOk()->assertJsonPath('data.status', 'REFUNDED')->assertJsonPath('data.amount_cents', 3000);
        $this->assertSame([], app(Reconciler::class)->checkCompany(7));
    }
}
