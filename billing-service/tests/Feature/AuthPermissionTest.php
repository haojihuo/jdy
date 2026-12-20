<?php

namespace Tests\Feature;

use Tests\TestCase;

/** 口令、平台管理员、财务权限（D8）、金额隐藏 */
class AuthPermissionTest extends TestCase
{
    public function test_internal_requires_token(): void
    {
        $this->getJson('/api/v1/internal/billing/entitlements/5')->assertStatus(403)->assertJsonPath('code', 'BILLING_FORBIDDEN');
        $this->getJson('/api/v1/internal/billing/entitlements/5', ['X-Billing-Internal-Token' => 'wrong'])->assertStatus(403);
        // 网关口令不能当内部口令用
        $this->getJson('/api/v1/internal/billing/entitlements/5', ['X-Billing-Internal-Token' => 'test-gateway-token'])->assertStatus(403);
        $this->getJson('/api/v1/internal/billing/entitlements/5', $this->internal(5))->assertOk()->assertJsonPath('code', 'OK');
    }

    public function test_internal_token_unconfigured_rejects_everything(): void
    {
        config(['billing.internal_token' => '']);
        $this->getJson('/api/v1/internal/billing/entitlements/5', ['X-Billing-Internal-Token' => ''])->assertStatus(403);
    }

    public function test_enterprise_requires_gateway_token_and_context(): void
    {
        $h = $this->gw(5);
        unset($h['X-Billing-Gateway-Token']);
        $this->getJson('/api/v1/billing/overview', $h)->assertStatus(403)->assertJsonPath('code', 'BILLING_FORBIDDEN');
        $h = $this->gw(5);
        $h['X-Billing-Gateway-Token'] = 'test-internal-token';
        $this->getJson('/api/v1/billing/overview', $h)->assertStatus(403);
        $h = $this->gw(5);
        unset($h['X-User-Id']);
        $this->getJson('/api/v1/billing/overview', $h)->assertStatus(401)->assertJsonPath('code', 'MISSING_AUTH_CONTEXT');
        $this->postJson('/api/v1/pay/notify/WECHAT_PAY', [])->assertStatus(403);
    }

    public function test_non_platform_admin_cannot_call_admin(): void
    {
        $this->getJson('/api/v1/billing/admin/editions', $this->gw(5, 10, 'super_admin', false))
            ->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ADMIN_REQUIRED');
        $this->postJson('/api/v1/billing/admin/credits', ['company_id' => 5, 'amount_cents' => 100, 'reason' => 'x'], $this->gw(1, 10, 'super_admin', false))
            ->assertStatus(403);
        $this->getJson('/api/v1/billing/admin/editions', $this->admin())->assertOk()->assertJsonPath('code', 'OK');
    }

    public function test_member_sees_no_amounts(): void
    {
        $this->fund(5, 5000);
        $member = $this->getJson('/api/v1/billing/overview', $this->gw(5, 11, 'member'))->assertOk();
        $this->assertArrayNotHasKey('wallet', $member->json('data'));
        $this->assertFalse($member->json('data.permissions.finance'));

        $admin = $this->getJson('/api/v1/billing/overview', $this->gw(5, 12, 'admin'))->assertOk();
        $this->assertArrayNotHasKey('wallet', $admin->json('data'));

        $super = $this->getJson('/api/v1/billing/overview', $this->gw(5, 10, 'super_admin'))->assertOk();
        $super->assertJsonPath('data.wallet.cash_cents', 5000);

        $cat = $this->getJson('/api/v1/billing/catalog', $this->gw(5, 11, 'member'))->assertOk();
        $this->assertTrue($cat->json('data.amounts_hidden'));
        foreach ($cat->json('data.editions') as $e) {
            foreach ($e['prices'] as $p) {
                $this->assertNull($p);
            }
            foreach ($e['skus'] as $p) {
                $this->assertNull($p['price_cents']);
            }
        }
        foreach ($cat->json('data.packs') as $p) {
            $this->assertNull($p['price_cents']);
        }
        $full = $this->getJson('/api/v1/billing/catalog', $this->gw(5));
        $this->assertNotNull($full->json('data.packs.0.price_cents'));
        $basic = collect($full->json('data.editions'))->firstWhere('code', 'BASIC');
        $this->assertSame(39900, $basic['prices']['MONTH']);

        $settings = $this->getJson('/api/v1/billing/settings', $this->gw(5, 11, 'member'))->assertOk();
        $this->assertArrayNotHasKey('low_balance_cents', $settings->json('data'));
        $this->assertArrayHasKey('overage_mode', $settings->json('data'));
    }

    public function test_finance_routes_need_finance_permission(): void
    {
        foreach (['member', 'admin'] as $role) {
            $this->getJson('/api/v1/billing/wallet', $this->gw(5, 11, $role))->assertStatus(403)->assertJsonPath('code', 'FINANCE_FORBIDDEN');
            $this->postJson('/api/v1/billing/quote', ['type' => 'NEW', 'sku_code' => 'BASIC_MONTH'], $this->gw(5, 11, $role))->assertStatus(403)->assertJsonPath('code', 'FINANCE_FORBIDDEN');
            $this->postJson('/api/v1/billing/recharges', ['amount_cents' => 10000, 'channel' => 'BANK_TRANSFER'], $this->gw(5, 11, $role))->assertStatus(403);
        }
        // 超管指定管理员 12 有财务权限
        $this->putJson('/api/v1/billing/settings', ['finance_admin_ids' => [12]], $this->gw(5, 10, 'super_admin'))->assertOk();
        $this->getJson('/api/v1/billing/wallet', $this->gw(5, 12, 'admin'))->assertOk();
        // 被指定的人降成成员后就没有了
        $this->getJson('/api/v1/billing/wallet', $this->gw(5, 12, 'member'))->assertStatus(403);
        // 财务管理员也不能改设置（只有超管）
        $this->putJson('/api/v1/billing/settings', ['alert_thresholds' => [50]], $this->gw(5, 12, 'admin'))->assertStatus(403)->assertJsonPath('code', 'FINANCE_FORBIDDEN');
        $this->postJson('/api/v1/billing/trial', [], $this->gw(5, 12, 'admin'))->assertStatus(403);
    }

    public function test_settings_change_is_audited_and_overage_needs_plan(): void
    {
        $this->putJson('/api/v1/billing/settings', ['overage_mode' => 'BALANCE'], $this->gw(5))
            ->assertStatus(403)->assertJsonPath('code', 'FEATURE_NOT_IN_PLAN')->assertJsonPath('data.feature', 'f_overage')->assertJsonPath('data.upgrade_to', 'PRO');
        $this->putOn(5, 'PRO');
        $this->putJson('/api/v1/billing/settings', ['overage_mode' => 'BALANCE', 'alert_thresholds' => [100, 50]], $this->gw(5))
            ->assertOk()->assertJsonPath('data.overage_mode', 'BALANCE')->assertJsonPath('data.alert_thresholds', [50, 100]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'settings.update', 'target_id' => '5', 'actor_user_id' => 10]);
    }
}
