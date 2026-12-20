<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\AiBridgeController;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

/** AI 接口的网关超时：慢的写接口要登记，不然网关先报「AI 服务不可达」而后台其实还在做 */
class Jdy2AiBridgeTimeoutTest extends TestCase
{
    public function test_confirming_an_action_card_gets_the_long_timeout(): void
    {
        config(['jdy2_guard.ai_default_timeout' => 60, 'jdy2_guard.ai_slow_timeout' => 600]);
        $method = new ReflectionMethod(AiBridgeController::class, 'resolveTimeout');
        $controller = (new ReflectionClass(AiBridgeController::class))->newInstanceWithoutConstructor();

        $this->assertSame(600, $method->invoke($controller, '/sessions/12/actions/34/confirm', 'POST'));
        $this->assertSame(60, $method->invoke($controller, '/sessions/12/actions/34/reject', 'POST'));
        $this->assertSame(60, $method->invoke($controller, '/sessions/12/actions/34', 'GET'));
        $this->assertSame(600, $method->invoke($controller, '/platform-content/guide/cards/3/approve', 'POST'));
        $this->assertSame(600, $method->invoke($controller, '/platform-content/guide/config/changes/3/approve', 'POST'));
    }

    /** 二次验证只转网关自己验过的；浏览器带的同名头、别的路径都不转 */
    public function test_verified_identity_is_only_forwarded_when_the_gateway_checked_it(): void
    {
        $method = new ReflectionMethod(AiBridgeController::class, 'headers');
        $controller = (new ReflectionClass(AiBridgeController::class))->newInstanceWithoutConstructor();
        $make = static function (string $path, int $staff): \Illuminate\Http\Request {
            $r = \Illuminate\Http\Request::create('/api/v1/ai-generator'.$path, 'POST');
            $r->headers->set('X-Ops-Verified', '99');
            $r->headers->set('X-Ops-Verify-Token', 'ovt1.a.b');
            $staff > 0 && $r->attributes->set('jdy2_ops_verified', $staff);

            return $r;
        };
        $card = '/platform-content/guide/cards/3/approve';
        $this->assertArrayNotHasKey('X-Ops-Verified', $method->invoke($controller, $make($card, 0)));
        $this->assertArrayNotHasKey('X-Ops-Verify-Token', $method->invoke($controller, $make($card, 0)));
        $this->assertSame('7', $method->invoke($controller, $make($card, 7))['X-Ops-Verified']);
        $this->assertArrayNotHasKey('X-Ops-Verified', $method->invoke($controller, $make('/sessions/1/chat', 7)));
    }
}
