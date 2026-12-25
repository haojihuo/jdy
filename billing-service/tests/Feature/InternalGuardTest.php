<?php

namespace Tests\Feature;

use Jdy2\InternalGuard\Testing\GuardContract;
use Tests\TestCase;

// 测试类在应用启动前就要用到共用包里的 trait
require_once dirname(__DIR__, 3).'/packages/jdy-internal-guard/load.php';

/** S19 M2：除白名单外，每条路由都要网关或内部服务的口令。用例在共用包 packages/jdy-internal-guard/src/Testing/GuardContract.php */
class InternalGuardTest extends TestCase
{
    use GuardContract;

    protected function guardedService(): string
    {
        return 'billing-service';
    }

    /** 成本核算器有自己的口令；网关口令和公共内部口令都不能拿来读流水、回填成本。成本埋点一个服务一把，交给它自己的中间件 */
    public function test_cost_routes_take_their_own_tokens(): void
    {
        foreach ([['GET', 'points/feed'], ['POST', 'points/costs']] as [$method, $path]) {
            $path = '/api/v1/internal/billing/'.$path;
            $this->assertSame('PASSED', $this->code($method, $path, ['X-Billing-Cost-Token' => $this->guardToken]));
            $this->assertSame('INTERNAL_TOKEN_REQUIRED', $this->code($method, $path, ['X-Billing-Gateway-Token' => $this->guardToken]));
            $this->assertSame('INTERNAL_TOKEN_REQUIRED', $this->code($method, $path, ['X-Billing-Internal-Token' => $this->guardToken]));
        }
        // 这层放行，但真正走完整条链时，不带口令仍被它自己的中间件拒绝
        $this->postJson('/api/v1/internal/billing/cost-events', [])->assertStatus(403)->assertJsonPath('code', 'BILLING_FORBIDDEN');
    }
}
