<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    public function test_healthz_reports_components_without_secrets(): void
    {
        $r = $this->getJson('/healthz');
        $r->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('db', 'ok')
            ->assertJsonPath('llm_providers.deepseek', true)
            ->assertJsonPath('llm_providers.kimi', true)
            ->assertJsonPath('sandbox_quota.active', 0);
        $this->assertSame(['bocha', 'zhipu', 'kimi'], $r->json('search_providers'));
        $this->assertStringNotContainsString('test-ds-a', $r->getContent());
    }

    public function test_ping(): void
    {
        $this->getJson('/api/v1/hardsys/ping')->assertOk()->assertJsonPath('pong', true);
        $this->get('/up')->assertOk();
    }
}
