<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 市场订单原路退款（product/15 MH3）：按行 / 按金额、原路拆（现金 / 赠送金 / 钱包）、待审占用、双人、幂等、驳回、老退款口挡住市场单、对账。
 */
class MarketRefundTest extends TestCase
{
    use MarketHelpers;

    private function refund(string $no, array $body): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/internal/billing/market/orders/{$no}/refunds", $body + ['reason' => '售后退款', 'operator_id' => 61], $this->mh());
    }

    public function test_line_refund_original_route_with_dual_review(): void
    {
        $no = $this->paidMarketOrder(5, 'MO-R', 6000, 4000); // 行 2：现金 4200 / 赠送 2800
        $r = $this->refund('MO-R', ['idempotency_key' => 'as-1', 'lines' => [['line_no' => 2, 'amount_cents' => 3500]], 'after_sale_no' => 'AS1'])
            ->assertOk()->assertJsonPath('data.status', 'PENDING')->assertJsonPath('data.amount_cents', 3500);
        $rno = $r->json('data.refund_no');
        $this->assertSame([2100, 1400, 0], [$r->json('data.to.cash_cents'), $r->json('data.to.gift_cents'), $r->json('data.to.typed_cents')]);
        // 幂等重放 / 冲突
        $this->refund('MO-R', ['idempotency_key' => 'as-1', 'lines' => [['line_no' => 2, 'amount_cents' => 3500]]])->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('data.refund_no', $rno);
        $this->refund('MO-R', ['idempotency_key' => 'as-1', 'amount_cents' => 1])->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        // 待审占用：同一行再退 3600 超了（7000 − 3500 = 3500）
        $this->refund('MO-R', ['idempotency_key' => 'as-2', 'lines' => [['line_no' => 2, 'amount_cents' => 3600]]])->assertStatus(409)->assertJsonPath('code', 'REFUND_EXCEEDS_PAID')
            ->assertJsonPath('data.refundable_cents', 3500);
        $this->refund('MO-R', ['idempotency_key' => 'as-3', 'lines' => [['line_no' => 9, 'amount_cents' => 1]]])->assertStatus(422);

        // 平台审批：发起人自己不能批；非平台 403
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rno}/approve", [], $this->admin(61))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rno}/approve", [], $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/billing/admin/market-refunds?status=PENDING', $this->admin())->assertOk()->assertJsonPath('data.items.0.refund_no', $rno);
        $cashBefore = (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents');
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rno}/approve", ['note' => 'ok'], $this->admin(900))->assertOk()->assertJsonPath('data.status', 'REFUNDED');
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rno}/approve", [], $this->admin(900))->assertOk(); // 幂等
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rno}/reject", ['note' => 'x'], $this->admin(900))->assertStatus(409);
        $this->assertSame($cashBefore + 2100, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $l2 = $this->line($no, 2);
        $this->assertSame([2100, 1400], [(int) $l2->refunded_cash_cents, (int) $l2->refunded_gift_cents]);
        $this->assertDatabaseHas('market_outbox', ['event_key' => $no.':REFUNDED:'.$rno]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'market.refund.approve']);
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));

        // market 侧已双人（approver ≠ operator）：直接执行；approver = operator 拒绝
        $this->refund('MO-R', ['idempotency_key' => 'as-4', 'amount_cents' => 100, 'approver_id' => 61])->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->refund('MO-R', ['idempotency_key' => 'as-5', 'amount_cents' => 3000, 'approver_id' => 62])->assertOk()->assertJsonPath('data.status', 'REFUNDED');
        // 按金额拆：两行剩余 3000 / 3500 按比例
        $this->assertSame(3000 + 3500, (int) DB::table('market_refunds')->where('status', 'REFUNDED')->sum('amount_cents'));
        $left = 10000 - 6500;
        $this->refund('MO-R', ['idempotency_key' => 'as-6', 'amount_cents' => $left + 1, 'approver_id' => 62])->assertStatus(409)->assertJsonPath('code', 'REFUND_EXCEEDS_PAID');
        $this->refund('MO-R', ['idempotency_key' => 'as-7', 'amount_cents' => $left, 'approver_id' => 62])->assertOk();
        $this->getJson('/api/v1/internal/billing/market/orders/MO-R/refunds', $this->mh())->assertOk()->assertJsonCount(3, 'data.items');
        $this->assertSame(10000, (int) DB::table('market_order_lines')->where('order_no', $no)->sum(DB::raw('refunded_cash_cents + refunded_gift_cents + refunded_typed_cents')));
        $this->assertSame(10000, (int) DB::table('wallets')->where('company_id', 5)->value('gift_cents') + (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
        $this->getJson("/api/v1/internal/billing/market/orders/{$no}", $this->mh())->assertOk()->assertJsonPath('data.refunded_cents', 10000);
    }

    public function test_reject_releases_reservation_and_unpaid_order_rejected(): void
    {
        $no = $this->paidMarketOrder(5, 'MO-RJ');
        $rno = $this->refund('MO-RJ', ['idempotency_key' => 'rj-1', 'amount_cents' => 10000])->assertOk()->json('data.refund_no');
        $this->refund('MO-RJ', ['idempotency_key' => 'rj-2', 'amount_cents' => 1])->assertStatus(409);
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rno}/reject", [], $this->admin())->assertStatus(422); // 驳回要写原因
        $this->postJson("/api/v1/billing/admin/market-refunds/{$rno}/reject", ['note' => '不符合'], $this->admin())->assertOk()->assertJsonPath('data.status', 'REJECTED');
        $this->assertDatabaseHas('market_outbox', ['event_key' => $no.':REFUND_REJECTED:'.$rno]);
        $this->refund('MO-RJ', ['idempotency_key' => 'rj-3', 'amount_cents' => 10000, 'approver_id' => 62])->assertOk()->assertJsonPath('data.status', 'REFUNDED');

        $this->marketOrder(5, 'MO-RJ2')->assertOk();
        $this->refund('MO-RJ2', ['idempotency_key' => 'rj-4', 'amount_cents' => 1])->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
        // 老的平台退款口不能退市场订单
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 100, 'reason' => 'x', 'order_no' => $no], $this->admin())
            ->assertStatus(409)->assertJsonPath('code', 'USE_MARKET_REFUND');
        $this->assertSame([], app(Reconciler::class)->checkCompany(5));
    }

    public function test_refund_back_to_prepaid_wallet(): void
    {
        $this->fund(6, 200000);
        $top = $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 6, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'PREPAID', 'amount_cents' => 100000, 'idempotency_key' => 'tp6r'],
            $this->internal(0, 'partner-service'))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$top}/pay", [], $this->gw(6))->assertOk();
        $no = $this->marketOrder(6, 'MO-RP', 50000)->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['source' => 'TYPED:PREPAID', 'use_gift' => false], $this->gw(6))->assertOk();
        $this->refund('MO-RP', ['idempotency_key' => 'rp-1', 'lines' => [['line_no' => 2, 'amount_cents' => 20000]], 'approver_id' => 62])->assertOk()
            ->assertJsonPath('data.to.typed_cents', 20000)->assertJsonPath('data.to.wallet_code', 'PREPAID');
        $this->assertSame(70000, (int) DB::table('typed_wallets')->where('company_id', 6)->where('wallet_code', 'PREPAID')->value('available_cents'));
        $this->assertSame([], app(Reconciler::class)->checkCompany(6));
    }

    /** MD 安全复核（资金口径）：预存款里用掉的「赠送子余额」退款时回赠送子余额，不变成可用余额（可随退出转现金再提走） */
    public function test_prepaid_gift_part_refunds_back_to_gift(): void
    {
        $this->fund(8, 200000);
        $top = $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 8, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'PREPAID', 'amount_cents' => 100000, 'idempotency_key' => 'tp8g'],
            $this->internal(0, 'partner-service'))->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$top}/pay", [], $this->gw(8))->assertOk();
        DB::transaction(fn () => app(\App\Billing\WalletService::class)->post(8, 'ADJUST', 'G8', 'test-typed-gift-8',
            [[\App\Billing\Support\Accounts::ADJUSTMENT, 'D', 30000], [\App\Billing\Support\Accounts::TYPED_GIFT, 'C', 30000, 'PREPAID']], '测试赠送', 1));
        $tw = fn () => DB::table('typed_wallets')->where('company_id', 8)->where('wallet_code', 'PREPAID')->first();
        $no = $this->marketOrder(8, 'MO-PG', 50000)->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['source' => 'TYPED:PREPAID', 'use_gift' => true], $this->gw(8))->assertOk();
        $this->assertSame([80000, 0], [(int) $tw()->available_cents, (int) $tw()->gift_cents]);
        // 部分退 20000：剩余钱包付款 50000 里赠送 30000 → 赠送回 12000、可用回 8000
        $this->refund('MO-PG', ['idempotency_key' => 'pg-1', 'lines' => [['line_no' => 2, 'amount_cents' => 20000]], 'approver_id' => 62])->assertOk();
        $this->assertSame([88000, 12000], [(int) $tw()->available_cents, (int) $tw()->gift_cents]);
        // 退完剩余 30000：剩余赠送 18000 全部回赠送
        $this->refund('MO-PG', ['idempotency_key' => 'pg-2', 'amount_cents' => 30000, 'approver_id' => 62])->assertOk();
        $this->assertSame([100000, 30000], [(int) $tw()->available_cents, (int) $tw()->gift_cents]);
        $this->assertSame([], app(Reconciler::class)->checkCompany(8));
    }
}
