<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** 权益快照、豁免（D4/D5）、/check 的错误码 */
class EntitlementCheckTest extends TestCase
{
    private function check(int $cid, array $body)
    {
        return $this->postJson('/api/v1/internal/billing/check', $body, $this->internal($cid));
    }

    public function test_new_company_gets_free_lazily(): void
    {
        $this->assertDatabaseMissing('subscriptions', ['company_id' => 5]);
        $r = $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5))->assertOk();
        $r->assertJsonPath('data.edition', 'FREE')->assertJsonPath('data.exempt', false)
            ->assertJsonPath('data.meters.ai_points.limit', 200)->assertJsonPath('data.meters.ai_points.type', 'FLOW')
            ->assertJsonPath('data.meters.max_employees.limit', 10)
            ->assertJsonPath('data.features.f_page_assist', 0)->assertJsonPath('data.features.f_ai_studio', 1)
            ->assertJsonPath('data.enforce', true);
        $this->assertNotEmpty($r->json('data.version'));
        $this->assertDatabaseHas('subscriptions', ['company_id' => 5, 'edition_code' => 'FREE', 'expires_at' => null]);
    }

    public function test_platform_bridge_internal_are_exempt(): void
    {
        $this->getJson('/api/v1/internal/billing/entitlements/1', $this->internal(1))->assertJsonPath('data.exempt', true)->assertJsonPath('data.edition', 'PLATFORM')
            ->assertJsonPath('data.meters.ai_points.limit', -1)->assertJsonPath('data.features.f_weboffice', 1);
        $this->getJson('/api/v1/internal/billing/entitlements/77', $this->internal(77))->assertJsonPath('data.exempt', true)->assertJsonPath('data.edition', 'BRIDGE');
        $this->assertDatabaseMissing('subscriptions', ['company_id' => 1]);

        $this->putOn(8, 'INTERNAL', null);
        $this->getJson('/api/v1/internal/billing/entitlements/8', $this->internal(8))->assertJsonPath('data.exempt', true)->assertJsonPath('data.edition', 'INTERNAL')
            ->assertJsonPath('data.expires_at', null);
        // 豁免企业所有检查放行，用量照记
        $this->check(1, ['meter' => 'f_weboffice'])->assertOk()->assertJsonPath('data.allowed', true);
        $this->check(8, ['meter' => 'max_employees', 'qty' => 1, 'current' => 99999])->assertOk();
        $this->commit(1, 'ai_points', 999999, 'p1')->assertOk();
        $this->assertDatabaseHas('usage_ledger', ['company_id' => 1, 'qty' => 999999, 'exempt' => 1]);
    }

    public function test_feature_check_returns_403(): void
    {
        $this->check(5, ['meter' => 'f_weboffice'])->assertStatus(403)
            ->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN')->assertJsonPath('data.feature', 'f_weboffice')->assertJsonPath('data.upgrade_to', 'PRO');
        // feature 字段也认
        $this->check(5, ['feature' => 'f_docgen_custom'])->assertStatus(403)->assertJsonPath('data.upgrade_to', 'BASIC');
        $this->check(5, ['feature' => 'f_survey'])->assertOk()->assertJsonPath('data.allowed', true);
        // strict=false：200 + allowed=false
        $this->check(5, ['meter' => 'f_weboffice', 'strict' => false])->assertOk()
            ->assertJsonPath('data.allowed', false)->assertJsonPath('data.reason_code', 'FEATURE_NOT_IN_PLAN')->assertJsonPath('data.http_status', 403);
    }

    public function test_stock_and_cap_and_reverse_cap(): void
    {
        $this->check(5, ['meter' => 'max_employees', 'qty' => 1, 'current' => 9])->assertOk();
        $this->check(5, ['meter' => 'max_employees', 'qty' => 1, 'current' => 10])->assertStatus(402)
            ->assertJsonPath('code', 'QUOTA_EXCEEDED')
            ->assertJsonPath('data', ['meter' => 'max_employees', 'name' => '成员', 'limit' => 10, 'used' => 10, 'need' => 11, 'unit' => '人', 'can_overage' => false, 'upgrade_to' => 'BASIC']);
        // 不给 current 时用上报的存量
        $this->postJson('/api/v1/internal/billing/stock-report', ['meter' => 'storage_mb', 'value' => 1024], $this->internal(5))->assertOk();
        $this->check(5, ['meter' => 'storage_mb', 'qty' => 1])->assertStatus(402);
        $this->check(5, ['meter' => 'single_file_mb', 'qty' => 21])->assertStatus(402)->assertJsonPath('data.upgrade_to', 'BASIC');
        // 越小越好：FREE 最短 60 分钟
        $this->check(5, ['meter' => 'df_min_schedule_minutes', 'qty' => 30])->assertStatus(402)->assertJsonPath('data.upgrade_to', 'BASIC');
        $this->check(5, ['meter' => 'df_min_schedule_minutes', 'qty' => 60])->assertOk();
        $this->check(5, ['meter' => 'df_min_schedule_minutes', 'qty' => 5])->assertStatus(402)->assertJsonPath('data.upgrade_to', 'FLAGSHIP');
        // 资源包加到 STOCK 上限
        $this->putOn(5, 'BASIC');
        DB::table('pack_instances')->insert(['company_id' => 5, 'meter_key' => 'max_employees', 'total' => 10, 'used' => 0, 'source' => 'GRANT', 'expires_at' => now()->addMonth()]);
        $this->check(5, ['meter' => 'max_employees', 'qty' => 1, 'current' => 39])->assertOk()->assertJsonPath('data.limit', 40);
    }

    public function test_enforce_switches(): void
    {
        DB::table('meters')->where('key', 'f_weboffice')->update(['enforce' => false]);
        $this->check(5, ['meter' => 'f_weboffice'])->assertOk()->assertJsonPath('data.allowed', true);
        config(['billing.enforce' => false]);
        $this->check(5, ['meter' => 'max_employees', 'qty' => 1, 'current' => 100])->assertOk();
        $this->commit(5, 'ai_points', 1000, 'k1')->assertOk()->assertJsonPath('data.charged_from.plan', 1000);
    }

    public function test_unknown_meter_and_validation(): void
    {
        $this->check(5, ['meter' => 'nope'])->assertStatus(422)->assertJsonPath('code', 'UNKNOWN_METER');
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'ai_points'], $this->internal(5))->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED');
        $this->commit(5, 'max_employees', 1, 'x')->assertStatus(422)->assertJsonPath('code', 'METER_NOT_FLOW');
        $this->postJson('/api/v1/internal/billing/commit', ['meter' => 'ai_points', 'qty' => 1, 'idempotency_key' => 'a'], ['X-Billing-Internal-Token' => 'test-internal-token'])
            ->assertStatus(422)->assertJsonPath('code', 'MISSING_COMPANY_ID');
    }
}
