<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/**
 * 审计 Z-090：业务接口只接受网关转来的请求（X-Gateway-Internal-Token），由开关分两步上线。
 */
class GatewayTokenTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, string> */
    private function headers(array $extra = []): array
    {
        return ['X-Company-Id' => '7', 'X-User-Id' => '42'] + $extra;
    }

    public function test_switch_off_only_warns(): void
    {
        config(['atomic.gateway_token' => 'gw-test-token', 'atomic.gateway_token_enforce' => false]);
        Log::spy();

        $this->getJson('/api/v1/ai/sessions', $this->headers())->assertOk();
        $this->getJson('/api/v1/ai/sessions', $this->headers(['X-Gateway-Internal-Token' => 'wrong']))->assertOk();

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context = []): bool {
            // 告警里不能出现口令值
            return $message === 'ai.gateway_token.not_enforced' && ! str_contains(json_encode($context), 'gw-test-token') && ! str_contains(json_encode($context), 'wrong');
        })->atLeast()->once();
    }

    public function test_switch_on_rejects_missing_and_wrong_tokens(): void
    {
        config(['atomic.gateway_token' => 'gw-test-token', 'atomic.gateway_token_enforce' => true]);

        $this->getJson('/api/v1/ai/sessions', $this->headers())
            ->assertStatus(401)->assertJsonPath('code', 'GATEWAY_TOKEN_INVALID');
        $this->getJson('/api/v1/ai/sessions', $this->headers(['X-Gateway-Internal-Token' => 'wrong']))
            ->assertStatus(401);
        $this->getJson('/api/v1/ai/meta')->assertStatus(401);

        $this->getJson('/api/v1/ai/sessions', $this->headers(['X-Gateway-Internal-Token' => 'gw-test-token']))->assertOk();
    }

    public function test_switch_on_with_empty_config_rejects_everything(): void
    {
        config(['atomic.gateway_token' => '', 'atomic.gateway_token_enforce' => true]);

        $this->getJson('/api/v1/ai/sessions', $this->headers())->assertStatus(401);
        $this->getJson('/api/v1/ai/sessions', $this->headers(['X-Gateway-Internal-Token' => '']))->assertStatus(401);
    }

    public function test_ai_internal_token_is_only_valid_inside_the_internal_group(): void
    {
        config(['atomic.gateway_token' => 'gw-test-token', 'atomic.gateway_token_enforce' => true, 'atomic.internal_token' => 'test-internal-token']);

        // 内部分组不要求网关口令（调用方是发布器回环 / hardsys，它们带的是 X-Ai-Internal-Token）
        config(['atomic.acl_enabled' => true]);
        $this->getJson('/api/v1/ai/internal/usage', ['X-Company-Id' => '7', 'X-Ai-Internal-Token' => 'test-internal-token'])->assertOk();
        $this->getJson('/api/v1/ai/internal/usage', ['X-Company-Id' => '7', 'X-Gateway-Internal-Token' => 'gw-test-token'])->assertStatus(403);

        // 复核 R2-19：内部口令（hardsys 也持有）不能当网关口令用，拿它调业务接口冒充成员必须被拒
        $this->getJson('/api/v1/ai/sessions', $this->headers(['X-Ai-Internal-Token' => 'test-internal-token']))->assertStatus(401);
        $this->getJson('/api/v1/ai/meta', ['X-Company-Id' => '999', 'X-User-Id' => '1', 'X-Ai-Internal-Token' => 'test-internal-token'])->assertStatus(401);
    }

    public function test_health_endpoints_stay_open(): void
    {
        config(['atomic.gateway_token' => 'gw-test-token', 'atomic.gateway_token_enforce' => true]);

        $this->get('/up')->assertOk();
        $this->get('/health')->assertOk();
    }
}
