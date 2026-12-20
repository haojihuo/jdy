<?php

namespace App\Domain\Companies;

use App\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 租户库 CRUD 探针服务（线上联调专用）。
 *
 * 目标：
 * - 固定 user_id=6、company_id=1 场景下，验证租户库是否可正常读写。
 * - 在 company-service 内直接做 MySQL/Mongo 的最小 CRUD 闭环。
 */
class TenantDatabaseCrudProbeService
{
    public function __construct(
        private readonly ProvisionDatabaseService $provisionService
    ) {}

    /**
     * 固定数据执行租户库建库+CRUD 探针。
     *
     * @return array<string, mixed>
     */
    public function runFixedProbe(): array
    {
        $fixedUserId = 6;
        $fixedCompanyId = 1;

        /** @var Company|null $company */
        $company = Company::query()->find($fixedCompanyId);
        if ($company === null) {
            return [
                'ok' => false,
                'http_status' => 404,
                'message' => 'company not found',
                'user_id' => $fixedUserId,
                'company_id' => $fixedCompanyId,
            ];
        }

        $provision = $this->provisionService->provision($company);
        if (($provision['status'] ?? null) !== 'ready') {
            return [
                'ok' => false,
                'http_status' => (int) ($provision['http_status'] ?? 409),
                'message' => 'tenant database is not ready',
                'user_id' => $fixedUserId,
                'company_id' => $fixedCompanyId,
                'provision' => $provision,
            ];
        }

        $tenantDbName = (string) ($provision['mysql_database'] ?? ('company_'.$fixedCompanyId));

        $mysqlProbe = $this->probeMysql($tenantDbName, $fixedUserId);
        $mongoProbe = $this->probeMongo($tenantDbName, $fixedUserId);

        $mongoPassed = (bool) ($mongoProbe['ok'] ?? false) || (($mongoProbe['status'] ?? '') === 'skipped');
        $ok = (bool) ($mysqlProbe['ok'] ?? false) && $mongoPassed;

        return [
            'ok' => $ok,
            'http_status' => $ok ? 200 : 500,
            'message' => $ok ? 'tenant db crud probe passed' : 'tenant db crud probe failed',
            'user_id' => $fixedUserId,
            'company_id' => $fixedCompanyId,
            'tenant_database' => [
                'mysql' => $tenantDbName,
                'mongodb' => $tenantDbName,
            ],
            'provision' => $provision,
            'mysql_probe' => $mysqlProbe,
            'mongo_probe' => $mongoProbe,
        ];
    }

    /**
     * 在租户 MySQL 库执行最小 CRUD。
     *
     * @return array<string, mixed>
     */
    private function probeMysql(string $databaseName, int $userId): array
    {
        $connectionName = 'tenant_probe_mysql';
        $table = 'tenant_probe_users';

        try {
            $this->configureTenantMysqlConnection($connectionName, $databaseName);

            if (! Schema::connection($connectionName)->hasTable($table)) {
                Schema::connection($connectionName)->create($table, function ($tbl): void {
                    $tbl->bigIncrements('id');
                    $tbl->unsignedBigInteger('user_id')->unique();
                    $tbl->string('nickname', 64);
                    $tbl->timestamps();
                });
            }

            DB::connection($connectionName)->table($table)->updateOrInsert(
                ['user_id' => $userId],
                ['nickname' => 'probe_user_6', 'updated_at' => now(), 'created_at' => now()]
            );

            $created = DB::connection($connectionName)->table($table)
                ->where('user_id', $userId)
                ->first();

            DB::connection($connectionName)->table($table)
                ->where('user_id', $userId)
                ->update(['nickname' => 'probe_user_6_updated', 'updated_at' => now()]);

            $updated = DB::connection($connectionName)->table($table)
                ->where('user_id', $userId)
                ->first();

            DB::connection($connectionName)->table($table)
                ->where('user_id', $userId)
                ->delete();

            $existsAfterDelete = DB::connection($connectionName)->table($table)
                ->where('user_id', $userId)
                ->exists();

            return [
                'ok' => ($created !== null) && ($updated !== null) && ! $existsAfterDelete,
                'table' => $table,
                'created' => $created,
                'updated' => $updated,
                'exists_after_delete' => $existsAfterDelete,
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
            ];
        } finally {
            DB::purge($connectionName);
        }
    }

    /**
     * 在租户 Mongo 库执行最小 CRUD。
     *
     * @return array<string, mixed>
     */
    private function probeMongo(string $databaseName, int $userId): array
    {
        if (! class_exists('MongoDB\\Driver\\Manager')) {
            return [
                'ok' => false,
                'status' => 'skipped',
                'message' => 'mongodb extension not installed',
            ];
        }

        try {
            $managerClass = 'MongoDB\\Driver\\Manager';
            $bulkClass = 'MongoDB\\Driver\\BulkWrite';
            $queryClass = 'MongoDB\\Driver\\Query';

            $manager = new $managerClass($this->buildMongoDsn());
            $namespace = $databaseName.'.tenant_probe_users';
            $docId = 'user_'.$userId;

            $insert = new $bulkClass();
            $insert->insert([
                '_id' => $docId,
                'user_id' => $userId,
                'nickname' => 'probe_user_6',
                'created_at' => now()->toDateTimeString(),
            ]);
            $manager->executeBulkWrite($namespace, $insert);

            $created = $manager->executeQuery($namespace, new $queryClass(['_id' => $docId]))->toArray();

            $update = new $bulkClass();
            $update->update(
                ['_id' => $docId],
                ['$set' => ['nickname' => 'probe_user_6_updated', 'updated_at' => now()->toDateTimeString()]]
            );
            $manager->executeBulkWrite($namespace, $update);

            $updated = $manager->executeQuery($namespace, new $queryClass(['_id' => $docId]))->toArray();

            $delete = new $bulkClass();
            $delete->delete(['_id' => $docId], ['limit' => 1]);
            $manager->executeBulkWrite($namespace, $delete);

            $afterDelete = $manager->executeQuery($namespace, new $queryClass(['_id' => $docId]))->toArray();

            return [
                'ok' => count($created) > 0 && count($updated) > 0 && count($afterDelete) === 0,
                'collection' => 'tenant_probe_users',
                'created_count' => count($created),
                'updated_count' => count($updated),
                'after_delete_count' => count($afterDelete),
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * 动态组装租户 MySQL 连接，避免污染默认连接配置。
     */
    private function configureTenantMysqlConnection(string $connectionName, string $databaseName): void
    {
        $base = config('database.connections.mysql', []);
        $base['database'] = $databaseName;

        config(["database.connections.{$connectionName}" => $base]);
        DB::purge($connectionName);
    }

    /**
     * 基于 tenant.mongodb 配置拼接 Mongo DSN。
     */
    private function buildMongoDsn(): string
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

