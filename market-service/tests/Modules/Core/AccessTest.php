<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\Features;
use Tests\TestCase;

/** 契约 §10.7：缺口令 403、委托会话 403、非平台 403、开关关闭写接口 403、内部口令 */
class AccessTest extends TestCase
{
    public function test_missing_gateway_token_is_403(): void
    {
        $this->getJson('/api/v1/market/my/licenses', ['X-Company-Id' => '5', 'X-User-Id' => '10'])->assertStatus(403)->assertJsonPath('code', 'MARKET_FORBIDDEN');
        $this->getJson('/api/v1/market/my/licenses', ['X-Market-Gateway-Token' => 'wrong', 'X-Company-Id' => '5', 'X-User-Id' => '10'])->assertStatus(403);
    }

    public function test_delegate_session_is_403_everywhere(): void
    {
        $this->getJson('/api/v1/market/my/licenses', $this->gw(5, 10, 'super_admin', false, 77))->assertStatus(403)->assertJsonPath('code', 'DELEGATE_FORBIDDEN');
        $this->getJson('/api/v1/market/admin/licenses', $this->gw(1, 900, 'super_admin', true, 77))->assertStatus(403)->assertJsonPath('code', 'DELEGATE_FORBIDDEN');
    }

    public function test_non_platform_cannot_reach_admin(): void
    {
        $this->getJson('/api/v1/market/admin/orders', $this->gw(5))->assertStatus(403)->assertJsonPath('code', 'PLATFORM_ONLY');
        $this->getJson('/api/v1/market/admin/orders', $this->admin())->assertOk()->assertJsonPath('code', 'OK');
    }

    public function test_market_disabled_blocks_enterprise_but_not_admin(): void
    {
        Features::override(['market' => false]);
        $this->getJson('/api/v1/market/my/licenses', $this->gw(5))->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED')->assertJsonPath('data.feature', 'market');
        $this->getJson('/api/v1/market/admin/products', $this->admin())->assertOk();
    }

    public function test_feature_switch_blocks_writes_only(): void
    {
        Features::override(['cart' => false]);
        $this->getJson('/api/v1/market/cart', $this->gw(5))->assertOk();
        $this->postJson('/api/v1/market/cart/items', ['sku_id' => 1], $this->gw(5))->assertStatus(403)->assertJsonPath('code', 'FEATURE_DISABLED')->assertJsonPath('data.feature', 'cart');
        Features::override(['subscription' => false]);
        $this->postJson('/api/v1/market/products/com.x.y/trial', [], $this->gw(5))->assertStatus(403)->assertJsonPath('data.feature', 'subscription');
    }

    public function test_internal_token_required(): void
    {
        $this->getJson('/api/v1/internal/market/menu-context?company_id=5')->assertStatus(403);
        $this->getJson('/api/v1/internal/market/menu-context?company_id=5', ['X-Market-Internal-Token' => 'test-gateway-token'])->assertStatus(403);
        // billing 回调只认专用口令
        $this->postJson('/api/v1/internal/market/billing-callback', [], $this->internal('billing'))->assertStatus(403);
    }

    public function test_menu_context_shape(): void
    {
        $d = $this->getJson('/api/v1/internal/market/menu-context?company_id=5&user_id=10', $this->internal('gateway'))->assertOk()->json('data');
        $this->assertTrue($d['enabled']);
        $this->assertContains('app-market_home', $d['app_market']['items']);
        $this->assertNotContains('app-market_cart', $d['app_market']['items']);
        $this->assertSame([], $d['platform']);
        $p = $this->getJson('/api/v1/internal/market/menu-context?company_id=1&user_id=900&platform_admin=1', $this->internal('gateway'))->json('data');
        $this->assertContains('platform-manage_market-orders', $p['platform']);
        Features::override(['market' => false]);
        $off = $this->getJson('/api/v1/internal/market/menu-context?company_id=5', $this->internal('gateway'))->json('data');
        $this->assertFalse($off['enabled']);
        $this->assertSame([], $off['app_market']['items']);
    }
}
