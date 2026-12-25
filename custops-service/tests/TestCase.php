<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/** 内存 sqlite + RefreshDatabase；口令都是 phpunit.xml 里的测试假值 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** 网关转发的平台管理员请求头（C0 §4.1） */
    protected function gw(int $userId = 900, bool $platformAdmin = true, string $token = 'test-gateway-token'): array
    {
        return [
            'X-Custops-Gateway-Token' => $token,
            'X-Company-Id' => '1',
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => 'super_admin',
            'X-Platform-Admin' => $platformAdmin ? '1' : '0',
            'X-Request-Id' => 'req-test-0001',
            'Accept' => 'application/json',
        ];
    }
}
