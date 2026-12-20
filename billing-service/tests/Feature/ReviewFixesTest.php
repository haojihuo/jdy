<?php

namespace Tests\Feature;

use App\Billing\Catalog;
use App\Billing\CompanyRegistry;
use App\Billing\FinanceService;
use App\Billing\Support\BillingException;
use App\Billing\Upstream\UpstreamSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** 复核（product/billing-handoff/R-review.md）P1-1 ~ P1-5 和 P2 资金类修复 */
class ReviewFixesTest extends TestCase
{
    private function quote(int $cid, array $body)
    {
        return $this->postJson('/api/v1/billing/quote', $body, $this->gw($cid));
    }

    private function buy(int $cid, array $body): array
    {
        $q = $this->quote($cid, $body)->assertOk();
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q->json('data.quote_id')], $this->gw($cid))->assertOk()->json('data.order_no');
        $this->fund($cid, (int) $q->json('data.payable_cents'));
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw($cid))->assertOk()->assertJsonPath('data.status', 'PAID');

        return $q->json('data');
    }

    // ---------------- P1-1 升级抵扣按实付 ----------------

    public function test_p1_1_reviewer_scenario_credit_never_exceeds_paid(): void
    {
        // PRO 年付（实付 999000）→ 续 1 个月 PRO 月付（实付 99900，周期变成 MONTH）→ 升级 FLAGSHIP
        $this->buy(5, ['type' => 'NEW', 'sku_code' => 'PRO_YEAR']);
        $this->buy(5, ['type' => 'RENEW', 'sku_code' => 'PRO_MONTH']);
        $this->assertSame('MONTH', DB::table('subscriptions')->where('company_id', 5)->value('cycle'));
        // 平台改价也不影响抵扣
        DB::table('skus')->where('code', 'PRO_MONTH')->update(['price_cents' => 999000]);
        app(Catalog::class)->flush();

        $q = $this->quote(5, ['type' => 'UPGRADE', 'sku_code' => 'FLAGSHIP_YEAR'])->assertOk();
        $credit = (int) $q->json('data.credit_cents');
        // 旧算法：99900/30 × ~395 天 ≈ 1,315,000；现在不超过实付合计 1,098,900
        $this->assertLessThanOrEqual(999000 + 99900, $credit);
        $this->assertGreaterThan(999000 + 99900 - 50, $credit);
        $this->assertSame((int) $q->json('data.list_cents') - $credit, (int) $q->json('data.payable_cents'));
        $this->assertLessThanOrEqual(1098900, (int) $q->json('data.breakdown.current.unused_paid_cents'));

        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q->json('data.quote_id')], $this->gw(5))->json('data.order_no');
        $this->fund(5, (int) $q->json('data.payable_cents'));
        $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5))->assertOk();
        $this->assertSame('FLAGSHIP', DB::table('subscriptions')->where('company_id', 5)->value('edition_code'));
        // 旧段作废，新段价值 = 带过来的抵扣 + 升级实付
        $live = DB::table('subscription_periods')->where('company_id', 5)->whereNull('voided_at')->get();
        $this->assertCount(1, $live);
        $this->assertSame('FLAGSHIP', $live[0]->edition_code);
        $this->assertLessThanOrEqual((int) $q->json('data.list_cents'), (int) $live[0]->paid_cents);
        $this->artisan('billing:reconcile')->assertExitCode(0);
    }

    public function test_p1_1_credit_capped_by_new_price_and_zero_for_trial(): void
    {
        $this->buy(5, ['type' => 'NEW', 'sku_code' => 'PRO_YEAR']);
        DB::table('skus')->where('code', 'FLAGSHIP_YEAR')->update(['price_cents' => 1000]);
        app(Catalog::class)->flush();
        $q = $this->quote(5, ['type' => 'UPGRADE', 'sku_code' => 'FLAGSHIP_YEAR'])->assertOk();
        $this->assertSame((int) $q->json('data.list_cents'), (int) $q->json('data.credit_cents'));
        $this->assertSame(0, (int) $q->json('data.payable_cents'));

        // 试用来的 PRO：没有抵扣
        $this->postJson('/api/v1/billing/trial', [], $this->gw(6))->assertOk();
        DB::table('skus')->where('code', 'FLAGSHIP_YEAR')->update(['price_cents' => 2999000]);
        app(Catalog::class)->flush();
        DB::table('subscriptions')->where('company_id', 6)->update(['is_trial' => false]); // 让它能报升级价
        $this->quote(6, ['type' => 'UPGRADE', 'sku_code' => 'FLAGSHIP_YEAR'])->assertOk()->assertJsonPath('data.credit_cents', 0);
    }

    // ---------------- P1-2 对公转账审核 ----------------

    public function test_p1_2_transfer_needs_receipt_fixed_amount_and_is_idempotent(): void
    {
        $no = $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 100, 'channel' => 'BANK_TRANSFER'], $this->gw(5))->assertOk()->json('data.recharge_no');
        // 没传回单：不能审
        $this->postJson("/api/v1/billing/admin/transfers/{$no}/approve", ['amount_cents' => 100], $this->admin())->assertStatus(409)->assertJsonPath('code', 'RECEIPT_REQUIRED');
        $this->postJson("/api/v1/billing/recharges/{$no}/receipt", ['url' => 'https://oss.example/r.png'], $this->gw(5))->assertOk();
        // 改金额：拒绝，一分钱都不进
        $this->postJson("/api/v1/billing/admin/transfers/{$no}/approve", ['amount_cents' => 100000000], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'AMOUNT_OVERRIDE_NOT_ALLOWED');
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        // 发起人自己不能审
        $this->postJson("/api/v1/billing/admin/transfers/{$no}/approve", [], $this->gw(1, 10, 'super_admin', true))->assertStatus(403);
        // 金额相同（旧页面会带上）可以
        $this->postJson("/api/v1/billing/admin/transfers/{$no}/approve", ['amount_cents' => 100], $this->admin(900))->assertOk()->assertJsonPath('data.status', 'APPROVED');
        // 重放：幂等，返回当前状态，不重复入账
        $this->postJson("/api/v1/billing/admin/transfers/{$no}/approve", [], $this->admin(901))->assertOk()->assertJsonPath('data.status', 'APPROVED');
        $this->assertSame(100, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
        $this->assertSame(1, DB::table('wallet_txns')->where('company_id', 5)->where('biz_type', 'RECHARGE')->count());
        $this->assertSame(100, (int) DB::table('recharges')->where('recharge_no', $no)->value('amount_cents'));
    }

    // ---------------- P1-3 不把无限企业降成免费版 ----------------

    private function upstreamOn(): void
    {
        config(['billing.auto_provision_check_upstream' => true, 'billing.company_url' => 'http://company.test', 'billing.rules_url' => 'http://rules.test']);
    }

    public function test_p1_3_auto_provision_reads_upstream_plan(): void
    {
        $this->upstreamOn();
        $plan = ['plan_id' => 100, 'plan_code' => 'UNLIMITED', 'is_platform' => false];
        $down = false;
        Http::fake(['company.test/api/v1/companies/me/subscription' => function () use (&$plan, &$down) {
            return $down ? Http::response('down', 502) : Http::response($plan);
        }]);

        // 上游是 UNLIMITED(100)：开 INTERNAL，不开 FREE
        $this->getJson('/api/v1/internal/billing/entitlements/40', $this->internal(40))->assertOk()
            ->assertJsonPath('data.exempt', true)->assertJsonPath('data.exempt_reason', 'INTERNAL')->assertJsonPath('data.edition', 'INTERNAL');
        $sub = DB::table('subscriptions')->where('company_id', 40)->first();
        $this->assertSame('MIGRATION', $sub->source);
        $this->assertSame('OK', $sub->upstream_sync_status);

        // 上游问不到：这次豁免、不落库；报价 503
        $down = true;
        $this->getJson('/api/v1/internal/billing/entitlements/41', $this->internal(41))->assertOk()
            ->assertJsonPath('data.exempt', true)->assertJsonPath('data.exempt_reason', 'PROVISION_PENDING');
        $this->assertNull(DB::table('subscriptions')->where('company_id', 41)->first());
        $this->quote(41, ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'])->assertStatus(503)->assertJsonPath('code', 'BILLING_UNAVAILABLE');

        // 恢复后（负缓存过了）再问：上游是 TRIAL → FREE
        $down = false;
        $plan = ['plan_id' => 1, 'plan_code' => 'TRIAL', 'is_platform' => false];
        Cache::flush();
        $this->getJson('/api/v1/internal/billing/entitlements/41', $this->internal(41))->assertOk()->assertJsonPath('data.edition', 'FREE');
        $this->assertSame('AUTO_FREE', DB::table('subscriptions')->where('company_id', 41)->value('source'));
    }

    public function test_p1_3_upstream_sync_never_downgrades_unlimited_company(): void
    {
        config(['billing.upstream_sync' => true, 'billing.company_url' => 'http://company.test']);
        DB::table('editions')->where('code', 'FREE')->update(['upstream_plan_id' => 5]);
        DB::table('editions')->where('code', 'INTERNAL')->update(['upstream_plan_id' => 100]);
        app(Catalog::class)->flush();
        Http::fake([
            'company.test/api/v1/companies/me/subscription' => Http::response(['plan_id' => 100, 'plan_code' => 'UNLIMITED', 'is_platform' => false]),
            'company.test/*' => Http::response(['ok' => true]),
        ]);
        $sync = app(UpstreamSync::class);

        // 自动开的免费版（当时没问上游）：改成 INTERNAL，不写回
        $this->getJson('/api/v1/internal/billing/entitlements/42', $this->internal(42))->assertOk()->assertJsonPath('data.edition', 'FREE');
        $this->assertSame('OK', $sync->syncCompany(42));
        $this->assertSame('INTERNAL', DB::table('subscriptions')->where('company_id', 42)->value('edition_code'));

        // 其他来源（回落 / 订单 / 试用）：拦下，告警
        $this->getJson('/api/v1/internal/billing/entitlements/43', $this->internal(43))->assertOk();
        DB::table('subscriptions')->where('company_id', 43)->update(['source' => 'FALLBACK_FREE']);
        $this->assertSame('BLOCKED', $sync->syncCompany(43));
        $this->assertSame('FREE', DB::table('subscriptions')->where('company_id', 43)->value('edition_code'));
        $this->assertDatabaseHas('alerts', ['type' => 'UPSTREAM_SYNC_BLOCKED']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/change-plan'));
        // BLOCKED 不进每分钟重试
        $this->assertSame(0, $sync->syncPending());

        // 平台显式指派：照常写回
        $this->putOn(44, 'FREE', null);
        $this->assertSame('OK', $sync->syncCompany(44));
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/customers/44/change-plan') && $r['plan_id'] === 5);
    }

    public function test_p2_platform_probe_negative_cached(): void
    {
        config(['billing.platform_probe' => true, 'billing.company_url' => 'http://company.test']);
        $calls = 0;
        Http::fake(['company.test/*' => function () use (&$calls) {
            $calls++;

            return Http::response('down', 502);
        }]);
        $reg = app(CompanyRegistry::class);
        $this->assertFalse($reg->isPlatform(50));
        $this->assertFalse($reg->isPlatform(50));
        $this->assertSame(1, $calls);
        $this->travel(31)->seconds();
        $this->assertFalse($reg->isPlatform(50));
        $this->assertSame(2, $calls);
    }

    // ---------------- P1-4 存量上报 ----------------

    public function test_p1_4_stock_report_decimals_per_service_summed(): void
    {
        $this->postJson('/api/v1/internal/billing/stock-report', ['meter' => 'storage_mb', 'value' => 100.2], $this->internal(5, 'oss-service'))
            ->assertOk()->assertJsonPath('data.value', 101);
        $this->postJson('/api/v1/internal/billing/stock-report', ['meter' => 'storage_mb', 'value' => '5.0001'], $this->internal(5, 'page-service'))
            ->assertOk()->assertJsonPath('data.total', 107);
        $this->postJson('/api/v1/internal/billing/stock-report', ['meter' => 'storage_mb', 'value' => 50], $this->internal(5, 'oss-service'))->assertOk();
        $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5))->assertJsonPath('data.meters.storage_mb.used', 56);
        $this->postJson('/api/v1/internal/billing/stock-report', ['meter' => 'storage_mb', 'value' => -1], $this->internal(5))->assertStatus(422);
        // STOCK 检查用合计
        $this->postJson('/api/v1/internal/billing/check', ['meter' => 'storage_mb', 'qty' => 1000], $this->internal(5))->assertStatus(402);
    }

    // ---------------- P1-5 预留幂等 + 续用余额原子 ----------------

    public function test_p1_5_reserve_idempotency_only_for_active_same_request(): void
    {
        $r = fn (string $key, int $qty) => $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'page_builds', 'qty' => $qty, 'idempotency_key' => $key], $this->internal(5));
        $id = $r('k1', 5)->assertOk()->json('data.reservation_id');
        $r('k1', 5)->assertOk()->assertJsonPath('data.duplicate', true)->assertJsonPath('data.reservation_id', $id);
        $r('k1', 6)->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT');
        $this->commit(5, 'page_builds', 5, 'c1', ['reservation_id' => $id])->assertOk();
        $r('k1', 5)->assertStatus(409)->assertJsonPath('code', 'IDEMPOTENCY_CONFLICT')->assertJsonPath('data.status', 'COMMITTED');

        $id2 = $r('k2', 1)->json('data.reservation_id');
        $this->postJson('/api/v1/internal/billing/release', ['reservation_id' => $id2], $this->internal(5))->assertOk();
        $r('k2', 1)->assertStatus(409);
        $r('k3', 1)->assertOk();
        $this->travel(31)->minutes();
        $r('k3', 1)->assertStatus(409); // 过期了（还没被清理）也不算
    }

    public function test_p1_5_overage_balance_is_held_atomically(): void
    {
        $this->putOn(5, 'PRO'); // ai_points 10000，0.05 元/点 = 5 分/点
        $this->putJson('/api/v1/billing/settings', ['overage_mode' => 'BALANCE'], $this->gw(5))->assertOk();
        DB::table('usage_monthly')->insert(['company_id' => 5, 'meter_key' => 'ai_points', 'month' => now()->format('Ym'), 'used' => 10000, 'plan_used' => 10000]);
        $this->fund(5, 500);
        $res = fn (string $k, int $q) => $this->postJson('/api/v1/internal/billing/reserve', ['meter' => 'ai_points', 'qty' => $q, 'idempotency_key' => $k], $this->internal(5));

        $id = $res('a', 80)->assertOk()->json('data.reservation_id'); // 预占 400 分
        $this->assertSame(4000000, (int) DB::table('wallets')->where('company_id', 5)->value('overage_held_micros'));
        // 第二笔：只剩 100 分可用
        $res('b', 80)->assertStatus(402)->assertJsonPath('code', 'INSUFFICIENT_BALANCE')->assertJsonPath('data.balance_cents', 100);
        $this->postJson('/api/v1/internal/billing/check', ['meter' => 'ai_points', 'qty' => 30], $this->internal(5))->assertStatus(402);
        // 释放 → 预占退回
        $this->postJson('/api/v1/internal/billing/release', ['reservation_id' => $id], $this->internal(5))->assertOk();
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('overage_held_micros'));
        $id = $res('c', 80)->assertOk()->json('data.reservation_id');
        // 提交：预占转成应付
        $this->commit(5, 'ai_points', 80, 'cc', ['reservation_id' => $id])->assertOk()->assertJsonPath('data.overage_cents', 400);
        $w = DB::table('wallets')->where('company_id', 5)->first();
        $this->assertSame(0, (int) $w->overage_held_micros);
        $this->assertSame(4000000, (int) $w->overage_pending_micros);
        $this->artisan('billing:reconcile')->assertExitCode(0);
    }

    // ---------------- P2 资金类 ----------------

    private function approvedTransfer(int $cid, int $amount): string
    {
        $no = $this->postJson('/api/v1/billing/recharges', ['amount_cents' => $amount, 'channel' => 'BANK_TRANSFER'], $this->gw($cid))->json('data.recharge_no');
        $this->postJson("/api/v1/billing/recharges/{$no}/receipt", ['file_id' => 9], $this->gw($cid))->assertOk();
        $this->postJson("/api/v1/billing/admin/transfers/{$no}/approve", [], $this->admin())->assertOk();

        return $no;
    }

    public function test_p2_refund_capped_by_original_recharge(): void
    {
        $rc = $this->approvedTransfer(5, 10000);
        $this->fund(5, 50000); // 别的钱：不影响这张充值单的上限
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 6000, 'reason' => 'a', 'recharge_no' => $rc], $this->admin(900))->assertOk();
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 4001, 'reason' => 'b', 'recharge_no' => $rc], $this->admin(900))
            ->assertStatus(409)->assertJsonPath('code', 'REFUND_EXCEEDS_PAID')->assertJsonPath('data.refundable_cents', 4000);
        // 页面把充值单号填在 order_no 里：一样按充值单算
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 4000, 'reason' => 'c', 'order_no' => $rc], $this->admin(900))
            ->assertOk()->assertJsonPath('data.recharge_no', $rc);
        $this->assertSame(10000, (int) DB::table('refunds')->where('recharge_no', $rc)->sum('amount_cents'));
        $this->postJson('/api/v1/billing/admin/refunds', ['company_id' => 5, 'amount_cents' => 1, 'reason' => 'd', 'recharge_no' => $rc], $this->admin(900))->assertStatus(409);
    }

    public function test_p2_mark_paid_checks_channel(): void
    {
        $no = $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 100, 'channel' => 'BANK_TRANSFER'], $this->gw(5))->json('data.recharge_no');
        $payNo = DB::table('recharges')->where('recharge_no', $no)->value('pay_no');
        try {
            app(FinanceService::class)->markPaid($payNo, 'T1', 0, 100, 'WECHAT_PAY');
            $this->fail('should reject');
        } catch (BillingException $e) {
            $this->assertSame('CHANNEL_MISMATCH', $e->errorCode);
        }
        $this->assertSame(0, (int) DB::table('wallets')->where('company_id', 5)->value('cash_cents'));
    }

    public function test_p2_pack_revalidated_at_payment(): void
    {
        $order = function (): string {
            $q = $this->quote(5, ['type' => 'PACK', 'sku_code' => 'PACK_SMS_1K'])->assertOk();

            return $this->postJson('/api/v1/billing/orders', ['quote_id' => $q->json('data.quote_id')], $this->gw(5))->json('data.order_no');
        };
        $pay = fn (string $no) => $this->postJson("/api/v1/billing/orders/{$no}/pay", [], $this->gw(5));
        $this->fund(5, 100000);

        $this->putOn(5, 'BASIC');
        $no = $order();
        $this->putOn(5, 'FREE', null); // 下单后回落免费版
        $pay($no)->assertStatus(409)->assertJsonPath('code', 'PACK_NOT_ALLOWED');

        $this->putOn(5, 'BASIC');
        $no = $order();
        DB::table('packs')->where('code', 'PACK_SMS_1K')->update(['price_cents' => 8900]);
        app(Catalog::class)->flush();
        $pay($no)->assertStatus(409)->assertJsonPath('code', 'QUOTE_STALE');

        $no = $order();
        DB::table('packs')->where('code', 'PACK_SMS_1K')->update(['status' => 0]);
        app(Catalog::class)->flush();
        $pay($no)->assertStatus(409)->assertJsonPath('code', 'PACK_NOT_FOR_SALE');
        $this->assertSame(0, DB::table('pack_instances')->where('company_id', 5)->count());
    }

    public function test_p2_platform_and_bridge_flags_not_editable(): void
    {
        $this->putJson('/api/v1/billing/admin/companies/5/flags', ['is_platform' => true, 'remark' => 'x'], $this->admin())
            ->assertStatus(422)->assertJsonPath('code', 'FLAG_NOT_EDITABLE');
        $this->putJson('/api/v1/billing/admin/companies/5/flags', ['is_bridge' => true, 'remark' => 'x'], $this->admin())->assertStatus(422);
        $this->assertFalse((bool) DB::table('company_settings')->where('company_id', 5)->value('is_platform'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'admin.company.flags.denied']);
        $this->putJson('/api/v1/billing/admin/companies/5/flags', ['auto_deduct_frozen' => false, 'remark' => '核查完'], $this->admin())->assertOk();
    }

    public function test_p2_assign_keeps_paid_downgrade_and_warns(): void
    {
        $this->putOn(5, 'PRO', '+10 days', 'MONTH');
        $this->buy(5, ['type' => 'DOWNGRADE', 'sku_code' => 'BASIC_MONTH']);
        $this->postJson('/api/v1/billing/admin/companies/5/subscription', ['edition_code' => 'PRO', 'expires_at' => now()->addDays(40)->toDateString(), 'remark' => '补偿'], $this->admin())
            ->assertOk()->assertJsonPath('data.warnings.0.code', 'PENDING_PAID_DOWNGRADE_KEPT')->assertJsonPath('data.pending_edition_code', 'BASIC');
        $this->travel(41)->days();
        $this->artisan('billing:lifecycle')->assertExitCode(0);
        $this->assertSame('BASIC', DB::table('subscriptions')->where('company_id', 5)->value('edition_code'));
    }

    public function test_p2_gift_expiry_enforced_and_reconciles(): void
    {
        // 带有效期的赠送金 3000（明天到期）+ 永久赠送金 500
        $mk = function (int $amount, ?string $exp) {
            $id = $this->postJson('/api/v1/billing/admin/wallet-adjustments', ['company_id' => 5, 'account' => 'GIFT', 'amount_cents' => $amount, 'reason' => 'g', 'gift_expires_at' => $exp], $this->admin(900))->assertOk()->json('data.id');
            $this->postJson("/api/v1/billing/admin/wallet-adjustments/{$id}/approve", [], $this->admin(901))->assertOk();
        };
        $mk(3000, now()->addDay()->toIso8601String());
        $mk(500, null);
        $this->postJson('/api/v1/billing/admin/wallet-adjustments', ['company_id' => 5, 'account' => 'GIFT', 'amount_cents' => 1, 'reason' => 'g', 'gift_expires_at' => now()->subDay()->toIso8601String()], $this->admin(900))->assertStatus(422);

        // 按量续用花掉 1000 分：先花快到期的批次
        $this->putOn(5, 'PRO');
        $this->putJson('/api/v1/billing/settings', ['overage_mode' => 'BALANCE'], $this->gw(5))->assertOk();
        DB::table('usage_monthly')->insert(['company_id' => 5, 'meter_key' => 'ai_points', 'month' => now()->format('Ym'), 'used' => 10000, 'plan_used' => 10000]);
        $this->commit(5, 'ai_points', 200, 'o1')->assertOk()->assertJsonPath('data.overage_cents', 1000);
        Artisan::call('billing:settle', ['--no-sync' => true]);
        $this->assertSame(2500, (int) DB::table('wallets')->where('company_id', 5)->value('gift_cents'));
        $this->assertSame(2000, (int) DB::table('gift_lots')->where('company_id', 5)->value('remaining_cents'));

        // 过期后（结算前）就不能再用：可用余额只有永久的 500
        $this->travel(2)->days();
        $this->postJson('/api/v1/internal/billing/check', ['meter' => 'ai_points', 'qty' => 101], $this->internal(5))->assertStatus(402)->assertJsonPath('data.balance_cents', 500);
        Artisan::call('billing:settle', ['--no-sync' => true]);
        $this->assertSame(500, (int) DB::table('wallets')->where('company_id', 5)->value('gift_cents'));
        $this->assertSame(1, DB::table('wallet_txns')->where('company_id', 5)->where('biz_type', 'GIFT_EXPIRE')->count());
        Artisan::call('billing:settle', ['--no-sync' => true]); // 重跑不重复扣
        $this->assertSame(1, DB::table('wallet_txns')->where('company_id', 5)->where('biz_type', 'GIFT_EXPIRE')->count());
        $this->artisan('billing:reconcile')->assertExitCode(0);
    }

    public function test_p2_expired_gift_cannot_pay_order(): void
    {
        $id = $this->postJson('/api/v1/billing/admin/wallet-adjustments', ['company_id' => 5, 'account' => 'GIFT', 'amount_cents' => 39900, 'reason' => 'g', 'gift_expires_at' => now()->addDay()->toIso8601String()], $this->admin(900))->json('data.id');
        $this->postJson("/api/v1/billing/admin/wallet-adjustments/{$id}/approve", [], $this->admin(901))->assertOk();
        $this->travel(2)->days();
        $q = $this->quote(5, ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'])->assertOk();
        $no = $this->postJson('/api/v1/billing/orders', ['quote_id' => $q->json('data.quote_id')], $this->gw(5))->json('data.order_no');
        $this->postJson("/api/v1/billing/orders/{$no}/pay", ['use_gift' => true], $this->gw(5))->assertStatus(402)->assertJsonPath('code', 'INSUFFICIENT_BALANCE');
    }
}
