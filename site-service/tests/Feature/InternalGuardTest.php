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
        return 'site-service';
    }

    /** 客户自有域名的官网转回来的留言和访问统计：没有网关口令也能到签名检查那一步，签名不对仍然拒绝 */
    public function test_origin_forward_reaches_its_own_signature_check(): void
    {
        foreach (['leads', 'visit'] as $what) {
            $this->postJson('/site-api/v1/origin/'.$what, [])->assertStatus(403)->assertJsonPath('code', 'ORIGIN_SIGN_INVALID');
        }
    }
}
