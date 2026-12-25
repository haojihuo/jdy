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
        return 'installer-service';
    }

    /** 计费来问实时用量，带的是计费那把口令；安装器自己的口令在这个接口上不算数，反过来也一样 */
    public function test_live_usage_takes_the_billing_token_only(): void
    {
        $ask = fn (string $path, string $header): string => $this->code('GET', '/api/v1/internal/installer/'.$path, [$header => $this->guardToken]);
        $this->assertSame('PASSED', $ask('live-usage', 'X-Billing-Internal-Token'));
        $this->assertSame('INTERNAL_TOKEN_REQUIRED', $ask('live-usage', 'X-Installer-Internal-Token'));
        config(['installer_market.billing.token' => '']);
        $this->assertSame('INTERNAL_TOKEN_REQUIRED', $ask('live-usage', 'X-Billing-Internal-Token'));
    }
}
