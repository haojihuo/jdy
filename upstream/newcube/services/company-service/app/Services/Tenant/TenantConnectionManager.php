<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\DB;

/**
 * 租户 MySQL 连接辅助（本服务对租户库执行业务 CRUD / migrations）。
 *
 * - 不承担建库：租户库须已由 {@see ProvisionDatabaseService} 创建（如 `company_1`）。
 * - 动态注册连接名 {@see MYSQL_CONNECTION}，避免覆盖默认 `mysql`。
 */
class TenantConnectionManager
{
    public const MYSQL_CONNECTION = 'tenant_mysql';

    public function tenantMysqlDatabaseName(int $companyId): string
    {
        $prefix = (string) config('tenant.db_prefix', 'company_');

        return $prefix.$companyId;
    }

    public function configureMysql(int $companyId): void
    {
        $template = (string) config('tenant.mysql_template_connection', 'mysql');
        $base = config("database.connections.{$template}", []);
        if (! is_array($base)) {
            throw new \RuntimeException("Missing database connection config: {$template}");
        }

        $base['database'] = $this->tenantMysqlDatabaseName($companyId);
        config(['database.connections.'.self::MYSQL_CONNECTION => $base]);
        DB::purge(self::MYSQL_CONNECTION);
    }
}
