<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\Artisan;

/**
 * 在指定公司的租户 MySQL 库上执行租户专用 migrations（路径 {@see TENANT_MIGRATIONS_PATH}）。
 *
 * 幂等：已执行的 migration 不会重复跑。
 */
class TenantMysqlMigrationService
{
    private const TENANT_MIGRATIONS_PATH = 'database/migrations/tenant_mysql';

    public function __construct(
        private readonly TenantConnectionManager $tenantConnectionManager
    ) {}

    public function ensureSchema(int $companyId): void
    {
        $this->tenantConnectionManager->configureMysql($companyId);
        if (\App\Support\Jdy2\TenantSchemaMarker::isFresh($companyId)) { // jdy2-audit: Z-126 schema marker (check)
            return;
        }

        // jdy2：库不存在时 migrate --force 会自己建库，所以已拆（或正在拆）的沙箱在这里也要挡
        \App\Support\Jdy2\Sandbox\SandboxCompanies::assertBuildable($companyId);

        Artisan::call('migrate', [
            '--database' => TenantConnectionManager::MYSQL_CONNECTION,
            '--path' => self::TENANT_MIGRATIONS_PATH,
            '--force' => true,
        ]);
        \App\Domain\SystemApps\Jdy2Close\CloseSchema::tryEnsure(TenantConnectionManager::MYSQL_CONNECTION); // jdy2-close: schema
        \App\Support\Jdy2\TenantSchemaMarker::mark($companyId); // jdy2-audit: Z-126 schema marker (mark)
    }
}
