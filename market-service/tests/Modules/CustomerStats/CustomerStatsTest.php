<?php

namespace Tests\Modules\CustomerStats;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * W3 客户统计（market 侧）：口令、参数校验、空库 0、授权 / 安装 / 订单金额 / 售后 / 工单计数、清单、不泄露正文。
 */
class CustomerStatsTest extends TestCase
{
    private const URL = '/api/v1/internal/market/customer-stats';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00:00', 'Asia/Shanghai'));
        config(['customer_stats.token' => 'cs-stats-token']);
    }

    /** X3 / E4：只认独立统计口令 */
    private function stats(): array
    {
        return ['X-Customer-Stats-Token' => 'cs-stats-token'];
    }

    private function seedData(): void
    {
        [$pid, $sku] = $this->makeProduct(['title' => '仓储管理']);
        $now = now();
        foreach ([['L1', 'ACTIVE', 'PERPETUAL'], ['L2', 'GRACE', 'SUBSCRIPTION'], ['L3', 'EXPIRED', 'TRIAL']] as $i => [$no, $st, $type]) {
            $lid = DB::table('lic_licenses')->insertGetId(['license_no' => $no, 'company_id' => 21, 'product_id' => $pid, 'type' => $type, 'mode' => 'COPY', 'state' => $st,
                'source' => 'ORDER', 'source_ref' => 'ref-'.$no, 'meta' => '{"secret":"SECRET-META"}', 'version_policy' => 'SECRET-POLICY', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('lic_installations')->insert(['installation_id' => 'ins-'.$no, 'license_id' => $lid, 'company_id' => 21, 'product_id' => $pid,
                'system_ids' => json_encode([5, 6]), 'state' => $i === 2 ? 'UNINSTALLED' : 'ACTIVE', 'created_at' => $now, 'updated_at' => $now]);
        }
        DB::table('lic_licenses')->insert(['license_no' => 'LX', 'company_id' => 22, 'product_id' => $pid, 'type' => 'FREE', 'mode' => 'COPY', 'state' => 'ACTIVE',
            'source' => 'ORDER', 'source_ref' => 'ref-LX', 'created_at' => $now, 'updated_at' => $now]);
        // 订单：近 12 月付 10000（退 3000），两年前付 5000，未付 1 单
        DB::table('mkt_orders')->insert([
            ['order_no' => 'O1', 'company_id' => 21, 'user_id' => 7, 'status' => 'COMPLETED', 'title' => '仓储管理', 'pay_cents' => 10000, 'paid_cents' => 10000, 'refunded_cents' => 3000,
                'paid_at' => '2026-11-01 10:00:00', 'target' => 'SECRET-TARGET', 'invoice' => 'SECRET-INVOICE', 'created_at' => $now, 'updated_at' => $now],
            ['order_no' => 'O2', 'company_id' => 21, 'user_id' => 7, 'status' => 'COMPLETED', 'title' => '旧单', 'pay_cents' => 5000, 'paid_cents' => 5000, 'refunded_cents' => 0,
                'paid_at' => '2024-11-01 10:00:00', 'target' => null, 'invoice' => null, 'created_at' => $now, 'updated_at' => $now],
            ['order_no' => 'O3', 'company_id' => 21, 'user_id' => 7, 'status' => 'PENDING_PAY', 'title' => '未付', 'pay_cents' => 800, 'paid_cents' => 0, 'refunded_cents' => 0,
                'paid_at' => null, 'target' => null, 'invoice' => null, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('mka_after_sales')->insert([
            ['as_no' => 'A1', 'company_id' => 21, 'user_id' => 7, 'order_no' => 'O1', 'kind' => 'QUALITY', 'line_nos' => '[1]', 'reason' => 'SECRET-REASON', 'evidence' => 'SECRET-EVIDENCE',
                'status' => 'PARTNER_HANDLING', 'created_at' => $now, 'updated_at' => $now],
            ['as_no' => 'A2', 'company_id' => 21, 'user_id' => 7, 'order_no' => 'O1', 'kind' => 'QUALITY', 'line_nos' => '[1]', 'reason' => null, 'evidence' => null,
                'status' => 'CLOSED', 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('mkv_work_orders')->insert(['wo_no' => 'W1', 'order_line_id' => 1, 'order_no' => 'O1', 'line_no' => 1, 'company_id' => 21, 'product_id' => $pid, 'sku_id' => $sku,
            'owner_partner_id' => 0, 'title' => '实施服务', 'pricing_mode' => 'FIXED', 'status' => 'IN_PROGRESS', 'terminate_reason' => 'SECRET-TERM', 'created_at' => $now, 'updated_at' => $now]);
    }

    public function test_internal_token_required(): void
    {
        $this->getJson(self::URL.'?company_ids=1')->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', ['X-Market-Internal-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::URL.'/1/inventory', ['X-Market-Gateway-Token' => 'test-gateway-token'])->assertStatus(403);
        // X3 / E4：本服务原有内部口令即使正确也不再放行
        $this->getJson(self::URL.'?company_ids=1', $this->internal())->assertStatus(403)->assertJsonPath('code', 'INTERNAL_TOKEN_INVALID');
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => 'bad'])->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', $this->stats())->assertOk();
        config(['customer_stats.token' => '']);
        $this->getJson(self::URL.'?company_ids=1', ['X-Customer-Stats-Token' => ''])->assertStatus(403);
        $this->getJson(self::URL.'?company_ids=1', $this->stats())->assertStatus(403);
    }

    public function test_company_ids_validation(): void
    {
        $h = $this->stats();
        $this->getJson(self::URL, $h)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids=1,-2', $h)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 201)), $h)->assertStatus(422)->assertJsonPath('code', 'TOO_MANY_IDS');
        $this->getJson(self::URL.'?company_ids='.implode(',', range(1, 200)), $h)->assertOk()->assertJsonCount(200, 'data.companies');
        $this->getJson(self::URL.'/x1/inventory', $h)->assertStatus(404);
    }

    public function test_empty_database_gives_zeros(): void
    {
        $r = $this->getJson(self::URL.'?company_ids=9', $this->stats())->assertOk()->assertJsonPath('data.service', 'market')->assertJsonPath('data.schema_version', 1);
        $this->assertSame([], $r->json('data.errors'));
        $item = $r->json('data.companies.9');
        foreach (['licenses', 'licenses_active', 'orders', 'orders_paid_cents', 'after_sales_open', 'installations', 'work_orders_open'] as $k) {
            $this->assertSame(0, $item[$k], $k);
        }
        $this->assertNull($item['last_paid_at']);
    }

    public function test_batch_counts(): void
    {
        $this->seedData();
        // 状态 ACTIVE 但已过期：不算 licenses_active
        [$pid] = $this->makeProduct();
        DB::table('lic_licenses')->insert(['license_no' => 'L9', 'company_id' => 21, 'product_id' => $pid, 'type' => 'SUBSCRIPTION', 'mode' => 'COPY', 'state' => 'ACTIVE',
            'source' => 'ORDER', 'source_ref' => 'ref-L9', 'expires_at' => '2026-12-01 00:00:00', 'created_at' => now(), 'updated_at' => now()]);
        $r = $this->getJson(self::URL.'?company_ids=21,22', $this->stats())->assertOk();
        $a = $r->json('data.companies.21');
        $b = $r->json('data.companies.22');
        $this->assertSame(4, $a['licenses']);
        $this->assertSame(2, $a['licenses_active']);
        $this->assertSame(['ACTIVE' => 2, 'EXPIRED' => 1, 'GRACE' => 1], $this->sorted($a['licenses_by_state']));
        $this->assertSame(3, $a['installations']);
        $this->assertSame(2, $a['installations_active']);
        $this->assertSame(3, $a['orders']);
        $this->assertSame(2, $a['orders_paid']);
        $this->assertSame(15000, $a['orders_paid_cents']);
        $this->assertSame(3000, $a['orders_refunded_cents']);
        $this->assertSame(10000, $a['orders_paid_12m_cents']);
        $this->assertSame('2026-11-01T10:00:00+08:00', $a['last_paid_at']);
        $this->assertSame(2, $a['after_sales']);
        $this->assertSame(1, $a['after_sales_open']);
        $this->assertSame(1, $a['work_orders']);
        $this->assertSame(1, $a['work_orders_open']);
        $this->assertSame(1, $b['licenses']);
        $this->assertSame(1, $b['licenses_active']);
        $this->assertSame(0, $b['orders']);
        $this->assertNoSecrets($r->getContent());
    }

    public function test_inventory_without_bodies(): void
    {
        $this->seedData();
        $r = $this->getJson(self::URL.'/21/inventory', $this->stats())->assertOk()->assertJsonPath('data.company_id', 21)
            ->assertJsonPath('data.truncated', false)->assertJsonPath('data.summary.licenses', 3);
        $this->assertCount(3, $r->json('data.licenses'));
        $this->assertSame('仓储管理', $r->json('data.licenses.0.product_name'));
        $this->assertNotEmpty($r->json('data.licenses.0.product_code'));
        $this->assertCount(3, $r->json('data.installations'));
        $this->assertSame([5, 6], $r->json('data.installations.0.system_ids'));
        $this->assertCount(3, $r->json('data.orders'));
        $this->assertSame(800, $r->json('data.orders.0.amount_cents'));
        $this->assertCount(1, $r->json('data.after_sales'), '只列未结');
        $this->assertCount(1, $r->json('data.work_orders'));
        $this->assertNoSecrets($r->getContent());
        // 订单只给最近 20
        for ($i = 0; $i < 25; $i++) {
            DB::table('mkt_orders')->insert(['order_no' => 'N'.$i, 'company_id' => 21, 'user_id' => 7, 'status' => 'CLOSED', 'title' => 't', 'created_at' => now(), 'updated_at' => now()]);
        }
        $this->assertCount(20, $this->getJson(self::URL.'/21/inventory', $this->stats())->json('data.orders'));
        $this->getJson(self::URL.'/99/inventory', $this->stats())->assertOk()->assertJsonPath('data.licenses', []);
    }

    private function sorted(array $a): array
    {
        ksort($a);

        return $a;
    }

    private function assertNoSecrets(string $json): void
    {
        foreach (['SECRET-', '"meta"', 'version_policy', '"target"', '"invoice"', '"reason"', '"evidence"', 'user_id'] as $needle) {
            $this->assertStringNotContainsString($needle, $json, $needle);
        }
    }
}
