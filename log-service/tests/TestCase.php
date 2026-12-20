<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /**
     * 写入口的头。gateway / log-digest 用各自的专属口令（X1 E4：口令与来源绑定）；其余来源用共享口令（compat 过渡期）。
     *
     * @return array<string, string>
     */
    protected function internal(string $service = 'gateway'): array
    {
        $token = match ($service) {
            'gateway' => 'test-log-source-gateway',
            'log-digest' => 'test-log-source-digest',
            default => 'test-log-internal-token',
        };

        return ['X-Log-Internal-Token' => $token, 'X-Service-Name' => $service];
    }

    /** @return array<string, string> */
    protected function admin(int $userId = 900, bool $platform = true): array
    {
        return [
            'X-Log-Gateway-Token' => 'test-log-gateway-token',
            'X-Platform-Admin' => $platform ? '1' : '0',
            'X-User-Id' => (string) $userId,
            'X-Company-Id' => '1',
        ];
    }

    /** @param list<array<string, mixed>> $records */
    protected function ingest(array $records, string $service = 'gateway'): TestResponse
    {
        return $this->postJson('/api/v1/internal/log/ingest', ['records' => $records], $this->internal($service));
    }
}
