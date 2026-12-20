<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * 数据面连接：物化 DDL/DML 前 configure 租户库；控制面仍走默认 mysql。
 */
final class TenantDataPlane
{
    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly ResultStorageResolver $storage,
    ) {}

    public function configureForCompany(?int $companyId): void
    {
        if ($companyId === null || $companyId < 1) {
            $this->clearTenantMysql();
            throw new InvalidArgumentException('MISSING_COMPANY_ID');
        }
        if (! $this->storage->usesTenantMysql($companyId)) {
            $this->clearTenantMysql();

            return;
        }
        $this->connections->configureMysql($companyId);
    }

    public function dataConnection(?int $companyId): string
    {
        return $this->storage->dataConnectionName($companyId);
    }

    private function clearTenantMysql(): void
    {
        DB::purge(TenantConnectionManager::MYSQL_CONNECTION);
        $connections = config('database.connections');
        if (! is_array($connections)) {
            return;
        }
        unset($connections[TenantConnectionManager::MYSQL_CONNECTION]);
        config(['database.connections' => $connections]);
    }

    public function db(?int $companyId): \Illuminate\Database\Connection
    {
        return DB::connection($this->dataConnection($companyId));
    }
}
