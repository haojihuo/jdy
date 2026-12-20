<?php

namespace Tests\Feature;

use App\Domain\Auth\LogSmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * jdy2 overlay 新增测试（平台后台 W1，A3 LG0）：LogSmsSender 不写验证码与完整手机号；
 * 以及回归：未登录且不带 Accept: application/json 时是 401 JSON，不是 500「Route [login] not defined」（修复在 B 包 Jdy2IdentityGuard Z-128）。
 */
class Jdy2LogHygieneTest extends TestCase
{
    use RefreshDatabase;

    public function test_unauthenticated_without_accept_json_is_401_json_not_500(): void
    {
        $res = $this->get('/api/v1/auth/wechat/bind/status');
        $res->assertStatus(401);
        $this->assertSame('Unauthenticated.', $res->json('message'));

        $this->call('GET', '/api/v1/auth/wechat/bind/status', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer bogus', 'HTTP_ACCEPT' => 'text/html'])
            ->assertStatus(401);
    }

    public function test_unauthenticated_with_accept_json_still_401(): void
    {
        $this->getJson('/api/v1/auth/wechat/bind/status')->assertStatus(401)->assertJson(['message' => 'Unauthenticated.']);
    }

    public function test_log_sms_sender_masks_mobile_and_omits_code(): void
    {
        $seen = [];
        Log::listen(function ($e) use (&$seen) {
            $seen[] = $e->message.' '.json_encode($e->context);
        });
        (new LogSmsSender)->send('13812345678', 'login', '493817');
        $all = implode("\n", $seen);
        $this->assertStringContainsString('138****5678', $all);
        $this->assertStringNotContainsString('13812345678', $all);
        $this->assertStringNotContainsString('493817', $all);
    }
}
