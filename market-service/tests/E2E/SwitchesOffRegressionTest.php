<?php

namespace Tests\E2E;

/**
 * 链路⑤：开关全关回归。market_off 进程 = 同一套临时库、所有 MARKET_*_ENABLED / MARKET_ENABLED=false（契约 §0.2）。
 *   - 企业端 / 伙伴端：MARKET_ENABLED 关 → 整个市场 403 FEATURE_DISABLED（MarketContext：读也挡，企业端入口整体隐藏）；
 *   - 平台端：照常可读可写（上线前要先建类目、上架自营商品）；
 *   - 网关的运行时快照（内部口）照常回答：已售授权不因开关关闭失效。
 */
final class SwitchesOffRegressionTest extends E2ETestCase
{
    public function test_switches_off(): void
    {
        foreach ([['GET', 'products/com.platform.e2e.safety'], ['POST', 'checkout'], ['POST', 'partner/works']] as [$m, $p]) {
            $r = $this->mkt($m, $p, $m === 'POST' ? ['items' => []] : null, 22, 10, 'super_admin', false, true);
            $this->assertSame(403, $r[0], $m.' '.$p.'：'.json_encode($r[1], JSON_UNESCAPED_UNICODE));
            $this->assertSame('FEATURE_DISABLED', $r[1]['code'] ?? null, $m.' '.$p);
        }
        // 平台端照常
        $this->assertSame(200, $this->adm('GET', 'categories', null, 900, true)[0], '平台端读');
        $c = $this->adm('POST', 'categories', ['kind' => 'BACK', 'code' => 'e2e-off-'.uniqid(), 'name' => '开关关闭时平台建类目'], 900, true);
        $this->assertSame(200, $c[0], '平台端写：'.json_encode($c[1], JSON_UNESCAPED_UNICODE));
        // 运行时快照（网关用）照常
        $snap = $this->http('GET', self::env('E2E_MARKET_OFF_URL').'/api/v1/internal/market/runtime-snapshot', ['company_id' => 22],
            ['X-Market-Internal-Token' => self::env('E2E_MARKET_INTERNAL_TOKEN'), 'X-Service-Name' => 'gateway']);
        $this->assertSame(200, $snap[0], '开关关闭时运行时快照照常：'.json_encode($snap[1], JSON_UNESCAPED_UNICODE));
        // 已售授权不受影响：同库的开关打开实例给的快照与关闭实例完全一样（自营链路先跑，22 有已售订阅授权 + 安装）
        $on = $this->http('GET', self::env('E2E_MARKET_URL').'/api/v1/internal/market/runtime-snapshot', ['company_id' => 22],
            ['X-Market-Internal-Token' => self::env('E2E_MARKET_INTERNAL_TOKEN'), 'X-Service-Name' => 'gateway']);
        $sold = (int) $this->val('market', 'SELECT COUNT(*) FROM lic_licenses WHERE company_id = 22');
        if ($sold > 0) {
            $lid = (int) $this->val('market', 'SELECT id FROM lic_licenses WHERE company_id = 22 ORDER BY id LIMIT 1');
            $this->assertStringContainsString('"license_id":'.$lid, json_encode($snap[1]['data'] ?? []), '开关全关后网关快照里仍有已售授权（按系统给 state）');
        }
        $this->assertEquals($on[1]['data'] ?? null, $snap[1]['data'] ?? null, '开关开 / 关两个实例给网关的快照一致（已售授权不受开关影响）');
        // 已有授权的企业端「我的应用」是读接口：MARKET_ENABLED 关时随市场入口一起隐藏（契约 §0.2），授权本身不变
        $this->assertSame($sold, (int) $this->val('market', 'SELECT COUNT(*) FROM lic_licenses WHERE company_id = 22'));
    }
}
