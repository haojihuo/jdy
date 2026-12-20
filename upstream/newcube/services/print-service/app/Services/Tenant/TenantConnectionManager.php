<?php

namespace App\Services\Tenant;

use App\Infrastructure\Mongo\TenantMongoWriter;
use Illuminate\Support\Facades\DB;

/**
 * 租户 MySQL / Mongo 连接辅助（供本服务对租户库执行业务 CRUD）。
 *
 * - 不承担建库：租户库须已由 company-service 或网关前置链路创建（如 `company_1`）。
 * - 通过动态注册连接名 {@see MYSQL_CONNECTION} 指向租户库，避免覆盖默认 `mysql` 连接。
 * - {@see buildMongoDsn()} 仅组装 URI；Mongo 读写走 {@see TenantMongoWriter}。
 */
class TenantConnectionManager
{
    /** Laravel 运行时动态追加的连接名，DB 使用 `connection(self::MYSQL_CONNECTION)`。 */
    public const MYSQL_CONNECTION = 'tenant_mysql';

    /**
     * 计算租户 MySQL 库名：前缀（默认 company_）+ 公司主键。
     */
    public function tenantMysqlDatabaseName(int $companyId): string
    {
        $prefix = (string) config('tenant.db_prefix', 'company_');

        return $prefix.$companyId;
    }

    /**
     * 克隆模板连接（`tenant.mysql_template_connection`，一般为 mysql），将 `database` 换为租户库名后写入 config 并 purge。
     */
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

    /**
     * 按 `config('tenant.mongodb')` / `.env` 中 `MONGODB_*` 组装 MongoDB 连接 DSN（含 authSource）。
     */
    public function buildMongoDsn(): string
    {
        $cfg = (array) config('tenant.mongodb', []);
        $host = (string) ($cfg['host'] ?? '127.0.0.1');
        $port = (int) ($cfg['port'] ?? 27017);
        $username = (string) ($cfg['username'] ?? '');
        $password = (string) ($cfg['password'] ?? '');
        $authDb = (string) ($cfg['auth_db'] ?? 'admin');

        if ($username !== '' && $password !== '') {
            return sprintf(
                'mongodb://%s:%s@%s:%d/?authSource=%s',
                rawurlencode($username),
                rawurlencode($password),
                $host,
                $port,
                rawurlencode($authDb)
            );
        }

        return sprintf('mongodb://%s:%d/', $host, $port);
    }
}
