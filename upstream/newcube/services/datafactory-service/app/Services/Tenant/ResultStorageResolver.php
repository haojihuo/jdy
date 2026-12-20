<?php

namespace App\Services\Tenant;

/**
 * 解析输出物理表应使用的 Laravel 连接名与登记用 storage 元数据。
 */
final class ResultStorageResolver
{
    public function __construct(
        private readonly TenantConnectionManager $connections,
    ) {}

    public function usesTenantMysql(?int $companyId): bool
    {
        $this->assertCompanyId($companyId);

        return config('datafactory.result_storage', 'tenant_mysql') !== 'main_mysql';
    }

    public function dataConnectionName(?int $companyId): string
    {
        $this->assertCompanyId($companyId);
        if (! $this->usesTenantMysql($companyId)) {
            return (string) config('database.default', 'mysql');
        }

        $expected = $this->connections->tenantMysqlDatabaseName($companyId);
        $actual = config('database.connections.'.TenantConnectionManager::MYSQL_CONNECTION.'.database');
        if (! is_string($actual) || $actual !== $expected) {
            throw new \RuntimeException('MISSING_COMPANY_ID');
        }

        return TenantConnectionManager::MYSQL_CONNECTION;
    }

    public function storageTypeForRegistry(?int $companyId): string
    {
        return $this->usesTenantMysql($companyId) ? 'tenant_mysql' : 'main_mysql';
    }

    public function storageDatabaseName(?int $companyId): ?string
    {
        $this->assertCompanyId($companyId);
        if (! $this->usesTenantMysql($companyId)) {
            return (string) config('database.connections.'.config('database.default', 'mysql').'.database');
        }

        return $this->connections->tenantMysqlDatabaseName($companyId);
    }

    private function assertCompanyId(?int $companyId): void
    {
        if ($companyId === null || $companyId < 1) {
            throw new \InvalidArgumentException('MISSING_COMPANY_ID');
        }
    }
}
