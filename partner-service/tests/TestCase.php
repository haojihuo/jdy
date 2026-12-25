<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

/**
 * 公共测试基类（各包共用）：内存 sqlite + RefreshDatabase。
 * 头部口令都是 phpunit.xml 里的测试假值。各包需要种子就在自己的 setUp 里 $this->seed(XxxSeeder::class)。
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    /** 网关转发的企业端 / 伙伴端 / 平台端请求头（契约 §2） */
    protected function gw(int $companyId, int $userId = 10, string $role = 'super_admin', bool $platformAdmin = false): array
    {
        return [
            'X-Partner-Gateway-Token' => 'test-gateway-token',
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Company-Role' => $role,
            'X-Platform-Admin' => $platformAdmin ? '1' : '0',
        ];
    }

    /** 平台管理员（平台企业 1 的超管） */
    protected function admin(int $userId = 900): array
    {
        return $this->gw(1, $userId, 'super_admin', true);
    }

    /** 服务间内部调用头 */
    protected function internal(int $companyId = 0, string $service = 'test-service'): array
    {
        return [
            'X-Partner-Internal-Token' => 'test-internal-token',
            'X-Service-Name' => $service,
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => '0',
        ];
    }
}
