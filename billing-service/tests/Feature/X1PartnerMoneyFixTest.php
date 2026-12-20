<?php

namespace Tests\Feature;

use App\Billing\Reconciler;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * X1 复核修复（product/partner-handoff/R1-security.md P1-4 / P1-5、R2-money.md P0-1 / P1-10）的回归用例。
 */
class X1PartnerMoneyFixTest extends TestCase
{
    private function pt(): array
    {
        return $this->internal(0, 'partner-service') + ['X-User-Id' => '501'];
    }

    /** 公共口令（12 个服务共用），哪怕自报 partner-service */
    private function shared(string $service = 'partner-service'): array
    {
        return ['X-Billing-Internal-Token' => 'test-internal-token', 'X-Company-Id' => '0', 'X-User-Id' => '1', 'X-Service-Name' => $service];
    }

    private function deposit(int $cid, int $amount): void
    {
        $this->fund($cid, $amount);
        $no = $this->postJson('/api/v1/internal/billing/orders', [
            'company_id' => $cid, 'type' => 'WALLET_TOPUP', 'target_wallet_type' => 'DEPOSIT', 'amount_cents' => $amount, 'idempotency_key' => 'x1dep-'.$cid.'-'.uniqid(),
        ], $this->pt())->assertOk()->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw($cid))->assertOk()->assertJsonPath('data.status', 'PAID');
    }

    /** R1 P1-4：伙伴资金 / 权益接口只认 partner 专用口令；公共口令（含自报 partner-service）一律 403，公共接口不受影响 */
    public function test_partner_routes_require_partner_caller_token(): void
    {
        $this->deposit(31, 100000);
        $h = $this->shared();
        $this->postJson('/api/v1/internal/billing/penalties', ['company_id' => 31, 'amount_cents' => 100, 'reason' => 'x', 'operator_id' => 1, 'approver_id' => 2, 'idempotency_key' => 'pn-x'], $h)
            ->assertStatus(403)->assertJsonPath('code', 'BILLING_FORBIDDEN');
        $this->postJson('/api/v1/internal/billing/typed-wallets/deduct', ['company_id' => 31, 'wallet_code' => 'DEPOSIT', 'amount_cents' => 1, 'operator_id' => 1, 'approver_id' => 2, 'reason' => 'x', 'idempotency_key' => 'd-x'], $h)->assertStatus(403);
        $this->postJson('/api/v1/internal/billing/gifts', ['company_id' => 31, 'idempotency_key' => 'g-x', 'items' => [['type' => 'GIFT_CASH', 'amount_cents' => 100]]], $h)->assertStatus(403);
        $this->putJson('/api/v1/internal/billing/sandbox-companies', ['sandbox_company_id' => 400, 'origin_company_id' => 31, 'payer_company_id' => 31], $h)->assertStatus(403);
        $this->postJson('/api/v1/internal/billing/orders/OD1/pay', ['sources' => ['MAIN']], $h)->assertStatus(403);
        $this->putJson('/api/v1/internal/billing/grants', ['company_id' => 31, 'source' => 'PARTNER', 'source_ref' => '1', 'items' => []], $this->shared('ai-service'))->assertStatus(403);
        $this->getJson('/api/v1/internal/billing/companies/31/summary', $h)->assertStatus(403);
        // 公共口令照常能用公共接口；partner 专用口令也能用公共接口
        $this->getJson('/api/v1/internal/billing/entitlements/31', $this->shared('ai-service'))->assertOk();
        $this->getJson('/api/v1/internal/billing/entitlements/31', $this->pt())->assertOk();
        // partner 口令：伙伴接口可用，审计里记的调用方是口令认定的 partner-service（不是自报的名字）
        $this->postJson('/api/v1/internal/billing/typed-wallets/freeze', ['company_id' => 31, 'wallet_code' => 'DEPOSIT', 'amount_cents' => 100, 'operator_id' => 1, 'reason' => 'x', 'idempotency_key' => 'f-x'],
            $this->pt() + ['X-Service-Name' => 'forged'])->assertOk();
        $this->assertSame('partner-service', DB::table('typed_wallet_ops')->where('idempotency_key', 'f-x')->value('service'));
    }

    /** R1 P1-4：伙伴口令没配置时，伙伴接口全部拒绝，不退回公共口令 */
    public function test_partner_routes_closed_when_partner_token_missing(): void
    {
        config(['billing.partner_caller_token' => '']);
        $this->getJson('/api/v1/internal/billing/typed-wallets/31', $this->pt())->assertStatus(403);
        $this->getJson('/api/v1/internal/billing/typed-wallets/31', $this->shared())->assertStatus(403);
    }

    /** R1 P1-4：双人审核两 id 必须不同 */
    public function test_penalty_and_deduct_require_distinct_ids(): void
    {
        $this->deposit(32, 100000);
        $this->postJson('/api/v1/internal/billing/penalties', ['company_id' => 32, 'amount_cents' => 100, 'reason' => 'x', 'operator_id' => 7, 'approver_id' => 7, 'idempotency_key' => 'pn-same'], $this->pt())
            ->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->postJson('/api/v1/internal/billing/penalties', ['company_id' => 32, 'amount_cents' => 100, 'reason' => 'x', 'operator_id' => 7, 'approver_id' => 8, 'idempotency_key' => 'pn-ok'], $this->pt())->assertOk();
        $this->assertDatabaseHas('penalties', ['company_id' => 32, 'operator_id' => 7, 'approver_id' => 8]);
    }

    /** R2 P0-1 兜底：应缴额没推到 0 时，reason_code=EXIT 的保证金退回跳过 EXCESS_ONLY，但必须双人 */
    public function test_exit_refund_skips_excess_only_but_needs_dual_review(): void
    {
        $this->deposit(33, 500000);
        $this->putJson('/api/v1/internal/billing/typed-wallets/33/DEPOSIT/requirement', ['required_cents' => 500000, 'revision' => 1], $this->pt())->assertOk();
        $base = ['company_id' => 33, 'wallet_code' => 'DEPOSIT', 'amount_cents' => 500000, 'operator_id' => 1, 'reason' => '退出冻结期满'];
        $op = fn (array $b) => $this->postJson('/api/v1/internal/billing/typed-wallets/refund-to-cash', $base + $b, $this->pt());
        // 不带 EXIT：被应缴额挡住（复现 R2 S1）
        $op(['idempotency_key' => 'e1', 'approver_id' => 2])->assertStatus(409)->assertJsonPath('code', 'WALLET_RULE_VIOLATION')->assertJsonPath('data.refundable_cents', 0);
        // EXIT：没有审核人 / 同一人 → 双人
        $op(['idempotency_key' => 'e2', 'reason_code' => 'EXIT'])->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $op(['idempotency_key' => 'e2', 'reason_code' => 'EXIT', 'approver_id' => 1])->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $op(['idempotency_key' => 'e2', 'reason_code' => 'EXIT', 'approver_id' => 2])->assertOk()->assertJsonPath('data.wallet.available_cents', 0);
        $this->assertSame(500000, (int) DB::table('wallets')->where('company_id', 33)->value('cash_cents'));
        $this->assertSame([], app(Reconciler::class)->checkCompany(33));
    }

    /** R1 P1-4：沙箱登记拒绝已有付费订单 / 在用其他版本的企业 */
    public function test_sandbox_put_rejects_real_customer(): void
    {
        $this->deposit(34, 100000); // 34 有一张已付订单
        $this->putJson('/api/v1/internal/billing/sandbox-companies', ['sandbox_company_id' => 34, 'origin_company_id' => 5, 'payer_company_id' => 9], $this->pt())
            ->assertStatus(409)->assertJsonPath('code', 'SANDBOX_TARGET_INVALID');
        $this->assertNotSame('SANDBOX', DB::table('subscriptions')->where('company_id', 34)->value('edition_code'));
        $this->putJson('/api/v1/internal/billing/sandbox-companies', ['sandbox_company_id' => 401, 'origin_company_id' => 5, 'payer_company_id' => 9], $this->pt())->assertOk();
    }

    /** R2 P1-10：summary 给出「对公转账审核中」的充值单 */
    public function test_summary_reports_recharges_in_review(): void
    {
        $this->fund(35, 1);
        DB::table('recharges')->insert(['recharge_no' => 'RC-X1', 'company_id' => 35, 'amount_cents' => 980000, 'channel' => 'TRANSFER', 'status' => 'SUBMITTED', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('recharges')->insert(['recharge_no' => 'RC-X2', 'company_id' => 35, 'amount_cents' => 5, 'channel' => 'TRANSFER', 'status' => 'PAID', 'created_at' => now(), 'updated_at' => now()]);
        $this->getJson('/api/v1/internal/billing/companies/35/summary', $this->pt())->assertOk()
            ->assertJsonPath('data.recharges_in_review', 1)->assertJsonPath('data.recharges_in_review_cents', 980000);
    }

    /** R1 P1-5：回调用专用口令；没配回调口令时只排队不发 */
    public function test_callback_uses_dedicated_token(): void
    {
        config(['billing.partner.callback_url' => 'http://partner.test/cb', 'billing.partner.internal_token' => 'general', 'billing.partner.callback_token' => '']);
        Http::fake(['partner.test/*' => Http::response(['code' => 'OK'])]);
        $this->fund(36, 100000);
        $no = $this->postJson('/api/v1/internal/billing/orders', ['company_id' => 36, 'type' => 'PARTNER_FEE', 'amount_cents' => 1000, 'idempotency_key' => 'x1cb'], $this->pt())->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(36))->assertOk();
        Http::assertNothingSent();
        $this->assertSame('PENDING', DB::table('partner_callbacks')->where('event_key', $no.':PAID')->value('status'));
        config(['billing.partner.callback_token' => 'cbtok']);
        app(\App\Billing\Partner\PartnerCallbackService::class)->dispatch();
        Http::assertSent(fn ($r) => $r->hasHeader('X-Partner-Internal-Token', 'cbtok'));
        $this->assertSame('DONE', DB::table('partner_callbacks')->where('event_key', $no.':PAID')->value('status'));
    }

    /** R2 P2-9：已执行的违约账单原路退回（现金退现金、保证金退回保证金、未缴欠款冲销），双人、幂等、只认 partner 口令，账平 */
    public function test_executed_penalty_reverse_refunds_original_route(): void
    {
        $this->deposit(37, 100000);   // 保证金 100000，现金 0
        $this->fund(37, 30000);        // 现金 30000
        $no = $this->postJson('/api/v1/internal/billing/penalties', [
            'company_id' => 37, 'amount_cents' => 200000, 'reason' => '违约', 'operator_id' => 7, 'approver_id' => 8, 'idempotency_key' => 'pn-rev',
            'deduct_order' => ['CASH', 'DEPOSIT'],
        ], $this->pt())->assertOk()->json('data.order_no');
        $rev = fn (array $b, ?array $h = null) => $this->postJson("/api/v1/internal/billing/penalties/{$no}/reverse",
            $b + ['reason' => '申诉成立', 'idempotency_key' => 'rev-1', 'operator_id' => 7, 'approver_id' => 9], $h ?? $this->pt());
        // 申诉期内（未执行）不能 reverse，要走 cancel
        $rev([])->assertStatus(409)->assertJsonPath('code', 'STATE_CONFLICT');
        $this->postJson("/api/v1/internal/billing/penalties/{$no}/execute", ['operator_id' => 7], $this->pt())->assertOk()->assertJsonPath('data.penalty.arrears_cents', 70000);
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 37)->value('cash_cents'));
        // 公共口令不能调；同一人不能
        $this->postJson("/api/v1/internal/billing/penalties/{$no}/reverse", ['reason' => 'x', 'idempotency_key' => 'rev-x', 'operator_id' => 7, 'approver_id' => 9], $this->shared())->assertStatus(403);
        $rev(['approver_id' => 7])->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $rev([])->assertOk()->assertJsonPath('data.penalty.status', 'REVERSED')->assertJsonPath('data.penalty.reversed_cash_cents', 30000)
            ->assertJsonPath('data.penalty.reversed_typed_cents', 100000)->assertJsonPath('data.penalty.written_off_cents', 70000)
            ->assertJsonPath('data.penalty.arrears_cents', 0)->assertJsonPath('data.status', 'CANCELLED')->assertJsonPath('data.due_cents', 0);
        $this->assertSame(30000, (int) DB::table('wallets')->where('company_id', 37)->value('cash_cents'));
        $this->assertSame(100000, (int) DB::table('typed_wallets')->where('company_id', 37)->where('wallet_code', 'DEPOSIT')->value('available_cents'));
        // 重放 / 换键再调都不会退第二次
        $rev([])->assertOk()->assertJsonPath('data.penalty.status', 'REVERSED');
        $rev(['idempotency_key' => 'rev-2'])->assertOk();
        $this->assertSame(30000, (int) DB::table('wallets')->where('company_id', 37)->value('cash_cents'));
        $this->assertSame(1, DB::table('wallet_txns')->where('biz_type', 'PENALTY_REVERSE')->where('biz_no', $no)->count());
        $this->assertSame([], app(Reconciler::class)->checkCompany(37));
        $this->getJson('/api/v1/internal/billing/companies/37/summary', $this->pt())->assertOk()->assertJsonPath('data.arrears_cents', 0);
        $this->assertTrue(DB::table('partner_callbacks')->where('event_key', $no.':REVERSED')->exists());
    }
}
