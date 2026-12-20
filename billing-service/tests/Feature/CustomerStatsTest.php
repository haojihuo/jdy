<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** W3 客户中心：customer-stats 内部统计（C0 §3.8）与平台端企业订单 / 流水（只读） */
class CustomerStatsTest extends TestCase
{
    private const P = '/api/v1/internal/billing/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        config(['customer_stats.token' => 'cs-stats-token']);
    }

    /** X3 / E4：只认独立统计口令 */
    private function h(): array
    {
        return ['X-Customer-Stats-Token' => 'cs-stats-token', 'X-Service-Name' => 'custops'];
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        $out = [];
        foreach (['subscriptions', 'company_settings', 'wallets', 'usage_monthly', 'subscription_logs', 'pack_instances', 'audit_logs'] as $t) {
            $out[$t] = DB::table($t)->count();
        }

        return $out;
    }

    public function test_token_required(): void
    {
        $this->getJson(self::P.'?company_ids=5')->assertStatus(403);
        $this->getJson(self::P.'?company_ids=5', ['X-Customer-Stats-Token' => 'wrong'])->assertStatus(403);
        $this->getJson(self::P.'/5/inventory', ['X-Company-Id' => '5'])->assertStatus(403);
        // X3 / E4：原来的 billing 内部口令（即使正确）和网关口令都不再放行
        $this->getJson(self::P.'?company_ids=5', ['X-Billing-Internal-Token' => (string) config('billing.internal_token')])->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::P.'?company_ids=5', ['X-Billing-Internal-Token' => 'test-gateway-token'])->assertStatus(403);
        $this->getJson(self::P.'?company_ids=5', $this->h())->assertOk();
        config(['customer_stats.token' => '']);
        $this->getJson(self::P.'?company_ids=5', ['X-Customer-Stats-Token' => ''])->assertStatus(403);
        $this->getJson(self::P.'?company_ids=5', $this->h())->assertStatus(403);
    }

    public function test_validation(): void
    {
        foreach (['', 'a', '0', '-2', '3,,4', '1.5'] as $bad) {
            $this->getJson(self::P.'?company_ids='.urlencode($bad), $this->h())->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        }
        $this->getJson(self::P.'?company_ids='.implode(',', range(1, 201)), $this->h())->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $this->getJson(self::P.'?company_ids='.implode(',', range(1, 200)).',7', $this->h())->assertOk();
        $this->getJson(self::P.'/x/inventory', $this->h())->assertStatus(404);
    }

    public function test_batch_values_and_read_only(): void
    {
        $this->putOn(5, 'PRO');
        $this->fund(5, 10000, 500);
        $this->commit(5, 'ai_points', 30, 'w3-ai-1')->assertOk();
        $limit = (int) DB::table('edition_quotas')->where('edition_code', 'PRO')->where('meter_key', 'max_records')->orderByDesc('version')->value('limit_value');
        DB::table('stock_report_values')->insert(['company_id' => 5, 'meter_key' => 'max_records', 'service' => 'forms-service', 'value' => intdiv(max($limit, 2), 2), 'reported_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('payments')->insert([
            ['pay_no' => 'P1', 'company_id' => 5, 'biz_type' => 'RECHARGE', 'biz_no' => 'R1', 'channel' => 'BANK_TRANSFER', 'amount_cents' => 10000, 'status' => 'PAID', 'paid_at' => now()->subMonths(2), 'created_at' => now(), 'updated_at' => now()],
            ['pay_no' => 'P2', 'company_id' => 5, 'biz_type' => 'RECHARGE', 'biz_no' => 'R2', 'channel' => 'BANK_TRANSFER', 'amount_cents' => 99999, 'status' => 'PAID', 'paid_at' => now()->subMonths(13), 'created_at' => now(), 'updated_at' => now()],
            ['pay_no' => 'P3', 'company_id' => 5, 'biz_type' => 'ORDER', 'biz_no' => 'O1', 'channel' => 'WECHAT_PAY', 'amount_cents' => 777, 'status' => 'PENDING', 'paid_at' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);
        DB::table('refunds')->insert(['refund_no' => 'RF1', 'company_id' => 5, 'amount_cents' => 2000, 'channel' => 'BANK_TRANSFER', 'reason' => 'x', 'status' => 'APPROVED',
            'requested_by' => 1, 'reviewed_by' => 2, 'reviewed_at' => now()->subMonth(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('wallets')->where('company_id', 5)->update(['overage_pending_micros' => 12345]);

        $before = $this->rowCounts();
        $r = $this->getJson(self::P.'?company_ids=5,6,1', $this->h())->assertOk()->assertJsonPath('code', 'OK')
            ->assertJsonPath('data.service', 'billing')->assertJsonPath('data.schema_version', 1);
        $this->assertSame($before, $this->rowCounts(), '只读：没订阅 / 没设置的企业不会被开通');
        $this->assertSame(['5', '6', '1'], array_map('strval', array_keys($r->json('data.companies'))));

        $a = $r->json('data.companies.5');
        $this->assertSame('PRO', $a['edition_code']);
        $this->assertSame('专业版', $a['edition_name']);
        $this->assertSame('MONTH', $a['cycle']);
        $this->assertSame('active', $a['sub_status']);
        $this->assertTrue($a['is_paid']);
        $this->assertFalse($a['is_trial']);
        $this->assertStringEndsWith('+08:00', $a['expires_at']);
        $this->assertSame(10000, $a['wallet_cash_cents']);
        $this->assertSame(500, $a['wallet_gift_cents']);
        $this->assertSame(2, $a['overage_pending_cents'], '12345 微元向上取整 = 2 分');
        $this->assertSame(30, $a['ai_points_month']);
        $this->assertIsInt($a['ai_points_limit']);
        $this->assertSame(8000, $a['paid_12m_cents'], '12 个月内实付 10000 − 退款 2000；13 个月前和未支付不算');
        if ($limit > 0) {
            $this->assertEqualsWithDelta(intdiv(max($limit, 2), 2) / $limit, $a['quota_max_ratio'], 0.0001);
        }
        $this->assertFalse($a['is_platform']);
        $this->assertFalse($a['is_sandbox']);

        $n = $r->json('data.companies.6');
        $this->assertNull($n['edition_code']);
        $this->assertSame('none', $n['sub_status']);
        $this->assertFalse($n['is_paid']);
        $this->assertSame(0, $n['wallet_cash_cents']);
        $this->assertSame(0, $n['ai_points_month']);
        $this->assertNull($n['ai_points_limit']);
        $this->assertNull($n['quota_max_ratio']);

        $p = $r->json('data.companies.1');
        $this->assertTrue($p['is_platform'], '平台企业（PLATFORM_COMPANY_ID 缺省 1）');
        $this->assertNull($p['ai_points_limit']);

        foreach (['edition_code', 'edition_name', 'cycle', 'sub_status', 'is_trial', 'is_paid', 'expires_at', 'grace_ends_at', 'wallet_cash_cents', 'wallet_gift_cents',
            'wallet_frozen_cents', 'overage_pending_cents', 'ai_points_month', 'ai_points_limit', 'paid_12m_cents', 'quota_max_ratio', 'is_platform', 'is_bridge', 'is_sandbox'] as $k) {
            $this->assertArrayHasKey($k, $n, 'C0 必有键 '.$k);
        }
    }

    public function test_sub_status_normalisation(): void
    {
        $this->putOn(5, 'BASIC');
        DB::table('subscriptions')->where('company_id', 5)->update(['expires_at' => now()->subDays(2), 'grace_ends_at' => now()->addDays(5)]);
        $this->putOn(6, 'BASIC');
        DB::table('subscriptions')->where('company_id', 6)->update(['expires_at' => now()->subDays(20), 'grace_ends_at' => now()->subDay()]);
        $this->putOn(7, 'PRO');
        DB::table('subscriptions')->where('company_id', 7)->update(['is_trial' => true]);
        $this->putOn(8, 'PRO');
        DB::table('company_settings')->updateOrInsert(['company_id' => 8], ['overage_suspended' => true, 'overage_mode' => 'BALANCE']);
        $this->putOn(9, 'SANDBOX', null);
        $c = $this->getJson(self::P.'?company_ids=5,6,7,8,9', $this->h())->assertOk()->json('data.companies');
        $this->assertSame('grace', $c['5']['sub_status']);
        $this->assertSame('expired', $c['6']['sub_status']);
        $this->assertSame('trial', $c['7']['sub_status']);
        $this->assertTrue($c['7']['is_trial']);
        $this->assertFalse($c['7']['is_paid'], '试用不算付费');
        $this->assertSame('frozen', $c['8']['sub_status']);
        $this->assertTrue($c['9']['is_sandbox']);
        $this->assertFalse($c['9']['is_paid']);
        $this->assertNull($c['9']['expires_at']);
    }

    public function test_inventory(): void
    {
        $this->putOn(5, 'PRO');
        $this->commit(5, 'ai_points', 12, 'w3-ai-2')->assertOk();
        DB::table('usage_monthly')->insert(['company_id' => 5, 'meter_key' => 'ai_points', 'month' => Carbon::now('Asia/Shanghai')->startOfMonth()->subMonths(2)->format('Ym'),
            'used' => 70, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pack_instances')->insert([
            ['company_id' => 5, 'pack_code' => null, 'meter_key' => 'ai_points', 'total' => 100, 'used' => 40, 'source' => 'GRANT', 'expires_at' => now()->addMonth(), 'created_at' => now(), 'updated_at' => now()],
            ['company_id' => 5, 'pack_code' => null, 'meter_key' => 'ai_points', 'total' => 100, 'used' => 0, 'source' => 'GRANT', 'expires_at' => now()->subDay(), 'created_at' => now(), 'updated_at' => now()],
        ]);
        $before = $this->rowCounts();
        $r = $this->getJson(self::P.'/5/inventory', $this->h())->assertOk();
        $this->assertSame($before, $this->rowCounts());
        $r->assertJsonPath('data.company_id', 5)->assertJsonPath('data.summary.edition_code', 'PRO')->assertJsonPath('data.truncated', false);
        $meters = collect($r->json('data.meters'))->keyBy('meter_key');
        $this->assertSame(12, $meters['ai_points']['used']);
        $this->assertIsInt($meters['ai_points']['limit']);
        $this->assertArrayHasKey('overage', $meters['ai_points']);
        $trend = $r->json('data.usage_trend');
        $this->assertCount(6, $trend);
        $this->assertSame(Carbon::now('Asia/Shanghai')->format('Y-m'), $trend[5]['month']);
        $this->assertSame(12, $trend[5]['ai_points']);
        $this->assertSame(70, $trend[3]['ai_points']);
        $this->assertNull($trend[0]['max_records'], '存量历史月份无数据 → null');
        $packs = $r->json('data.packs');
        $this->assertCount(1, $packs, '过期的不列');
        $this->assertSame(60, $packs[0]['remaining']);

        // 没有任何计费数据的企业也 200
        $this->getJson(self::P.'/66/inventory', $this->h())->assertOk()->assertJsonPath('data.summary.sub_status', 'none')->assertJsonPath('data.packs', []);
    }

    public function test_admin_orders_and_ledger(): void
    {
        $this->putOn(5, 'PRO');
        $this->fund(5, 5000, 300);
        DB::table('orders')->insert([
            ['order_no' => 'O-A', 'company_id' => 5, 'type' => 'EDITION', 'edition_code' => 'PRO', 'cycle' => 'YEAR', 'payable_cents' => 100, 'paid_cash_cents' => 100, 'status' => 'PAID',
                'invoice_title' => '某公司抬头', 'invoice_tax_no' => 'TAXNO123', 'paid_at' => now(), 'created_at' => now()->subDay(), 'updated_at' => now()],
            ['order_no' => 'O-B', 'company_id' => 5, 'type' => 'PACK', 'edition_code' => null, 'cycle' => null, 'payable_cents' => 50, 'paid_cash_cents' => 0, 'status' => 'PENDING',
                'invoice_title' => null, 'invoice_tax_no' => null, 'paid_at' => null, 'created_at' => now(), 'updated_at' => now()],
            ['order_no' => 'O-C', 'company_id' => 6, 'type' => 'PACK', 'edition_code' => null, 'cycle' => null, 'payable_cents' => 50, 'paid_cash_cents' => 0, 'status' => 'PENDING',
                'invoice_title' => null, 'invoice_tax_no' => null, 'paid_at' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        // 非平台管理员 / 没网关口令
        $this->getJson('/api/v1/billing/admin/companies/5/orders', $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/billing/admin/companies/5/ledger', $this->gw(5))->assertStatus(403);
        $this->getJson('/api/v1/billing/admin/companies/5/orders', $this->h())->assertStatus(403);

        $o = $this->getJson('/api/v1/billing/admin/companies/5/orders', $this->admin())->assertOk();
        $this->assertSame(['O-B', 'O-A'], array_column($o->json('data.items'), 'order_no'), '只列本企业，新的在前');
        $this->assertSame(2, $o->json('data.total'));
        $this->assertStringNotContainsString('TAXNO123', $o->getContent());
        $this->getJson('/api/v1/billing/admin/companies/5/orders?status=PAID', $this->admin())->assertOk()->assertJsonPath('data.total', 1)->assertJsonPath('data.items.0.order_no', 'O-A');
        $this->getJson('/api/v1/billing/admin/companies/5/orders?limit=101', $this->admin())->assertStatus(422);
        $this->getJson('/api/v1/billing/admin/companies/5/orders?status=bogus', $this->admin())->assertStatus(422);

        $l = $this->getJson('/api/v1/billing/admin/companies/5/ledger', $this->admin())->assertOk();
        $l->assertJsonPath('data.wallet.cash_cents', 5000)->assertJsonPath('data.wallet.gift_cents', 300);
        $items = collect($l->json('data.items'));
        $this->assertSame(5000, $items->firstWhere('biz_type', 'RECHARGE')['cash_delta_cents']);
        $this->assertSame(300, $items->firstWhere('biz_type', 'ADJUST')['gift_delta_cents']);
        $this->getJson('/api/v1/billing/admin/companies/5/ledger?biz_type=RECHARGE', $this->admin())->assertOk()->assertJsonPath('data.total', 1);
        $this->getJson('/api/v1/billing/admin/companies/5/ledger?from=2000-01-01&to=2000-01-02', $this->admin())->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/v1/billing/admin/companies/6/ledger', $this->admin())->assertOk()->assertJsonPath('data.items', [])->assertJsonPath('data.wallet.cash_cents', 0);
    }
}
