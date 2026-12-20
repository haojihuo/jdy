<?php

namespace App\Services\Tenant;

use Illuminate\Support\Facades\Schema;

/**
 * 租户库连通性与最小 CRUD 探针（联调 / 验收用，非正式业务域逻辑）。
 *
 * 在已存在的租户库 {@see TenantConnectionManager::tenantMysqlDatabaseName} 上，
 * 对 MySQL 表与 Mongo 集合 `tenant_service_probe` 做一轮写入闭环；建库不在本服务内完成。
 */
class TenantSelfCrudProbeService
{
    /** 写入响应 JSON，便于多服务并行联调时区分请求落到哪一实例。 */
    private const SERVICE_LABEL = 'orchestration-service';

    /** Mongo 探针文档 `_id` 前缀，避免多服务同库探针时主键冲突。 */
    private const MONGO_DOC_PREFIX = 'svc_orchestration';

    /**
     * @param TenantConnectionManager $connections 按 `company_id` 注册动态 MySQL 连接并构建 Mongo DSN
     */
    public function __construct(
        private readonly TenantConnectionManager $connections
    ) {}

    /**
     * 联调入口：校验租户开关与 `company_id`，再分别探测 MySQL、Mongo。
     *
     * @return array<string, mixed> 含 tenant_database、mysql_probe、mongo_probe；mongo 为 skipped 时表示跳过探测
     */
    public function run(int $companyId): array
    {
        if (! config('tenant.enabled')) {
            return [
                'ok' => false,
                'http_status' => 503,
                'message' => 'tenant mode disabled for this service',
                'service' => self::SERVICE_LABEL,
            ];
        }

        if ($companyId <= 0) {
            return [
                'ok' => false,
                'http_status' => 422,
                'message' => 'company_id is required (header X-Company-Id)',
                'service' => self::SERVICE_LABEL,
            ];
        }

        $this->connections->configureMysql($companyId);
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);

        $mysql = $this->probeMysql($companyId);
        $mongo = $this->probeMongo($dbName, $companyId);

        $mongoOk = (bool) ($mongo['ok'] ?? false) || (($mongo['status'] ?? '') === 'skipped');
        $ok = (bool) ($mysql['ok'] ?? false) && $mongoOk;

        return [
            'ok' => $ok,
            'http_status' => $ok ? 200 : 500,
            'message' => $ok ? 'tenant self crud probe passed' : 'tenant self crud probe failed',
            'service' => self::SERVICE_LABEL,
            'company_id' => $companyId,
            'tenant_database' => [
                'mysql' => $dbName,
                'mongodb' => $dbName,
            ],
            'mysql_probe' => $mysql,
            'mongo_probe' => $mongo,
        ];
    }

    /**
     * MySQL：在租户库中创建（若尚无）表 `tenant_service_probe`，并做 upsert、更新、删除闭环。
     *
     * @return array<string, mixed>
     */
    private function probeMysql(int $companyId): array
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        // 与 Mongo 集合同名，便于在单一命名空间下联调辨认；正式业务请使用各服务独立业务表。
        $table = 'tenant_service_probe';

        try {
            if (! Schema::connection($conn)->hasTable($table)) {
                Schema::connection($conn)->create($table, function ($tbl): void {
                    $tbl->bigIncrements('id');
                    $tbl->unsignedBigInteger('company_id')->unique();
                    $tbl->string('note', 128);
                    $tbl->timestamps();
                });
            }

            \Illuminate\Support\Facades\DB::connection($conn)->table($table)->updateOrInsert(
                ['company_id' => $companyId],
                ['note' => self::SERVICE_LABEL, 'updated_at' => now(), 'created_at' => now()]
            );

            $row = \Illuminate\Support\Facades\DB::connection($conn)->table($table)
                ->where('company_id', $companyId)
                ->first();

            \Illuminate\Support\Facades\DB::connection($conn)->table($table)
                ->where('company_id', $companyId)
                ->update(['note' => self::SERVICE_LABEL.'-updated', 'updated_at' => now()]);

            $updated = \Illuminate\Support\Facades\DB::connection($conn)->table($table)
                ->where('company_id', $companyId)
                ->first();

            \Illuminate\Support\Facades\DB::connection($conn)->table($table)
                ->where('company_id', $companyId)
                ->delete();

            $exists = \Illuminate\Support\Facades\DB::connection($conn)->table($table)
                ->where('company_id', $companyId)
                ->exists();

            return [
                'ok' => $row !== null && $updated !== null && ! $exists,
                'table' => $table,
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        } finally {
            \Illuminate\Support\Facades\DB::purge($conn);
        }
    }

    /**
     * MongoDB：使用 `mongodb` 扩展驱动类在租户库下集合 `tenant_service_probe` 执行插入、更新、删除。
     *
     * @return array<string, mixed> ok=false 且带 skipped 表示未启用或未装扩展，由外层合并判定是否通过
     */
    private function probeMongo(string $databaseName, int $companyId): array
    {
        if (! (bool) config('tenant.mongodb_enabled', true)) {
            return ['ok' => false, 'status' => 'skipped', 'message' => 'mongodb disabled'];
        }

        if (! class_exists('MongoDB\\Driver\\Manager')) {
            return ['ok' => false, 'status' => 'skipped', 'message' => 'mongodb extension not installed'];
        }

        try {
            $managerClass = 'MongoDB\\Driver\\Manager';
            $bulkClass = 'MongoDB\\Driver\\BulkWrite';
            $queryClass = 'MongoDB\\Driver\\Query';

            $manager = new $managerClass($this->connections->buildMongoDsn());
            $namespace = $databaseName.'.tenant_service_probe';
            $docId = self::MONGO_DOC_PREFIX.'_'.$companyId;

            $insert = new $bulkClass();
            $insert->insert(['_id' => $docId, 'company_id' => $companyId, 'note' => self::SERVICE_LABEL]);
            $manager->executeBulkWrite($namespace, $insert);

            $created = $manager->executeQuery($namespace, new $queryClass(['_id' => $docId]))->toArray();

            $update = new $bulkClass();
            $update->update(['_id' => $docId], ['$set' => ['note' => self::SERVICE_LABEL.'-updated']]);
            $manager->executeBulkWrite($namespace, $update);

            $delete = new $bulkClass();
            $delete->delete(['_id' => $docId], ['limit' => 1]);
            $manager->executeBulkWrite($namespace, $delete);

            $after = $manager->executeQuery($namespace, new $queryClass(['_id' => $docId]))->toArray();

            return [
                'ok' => count($created) > 0 && count($after) === 0,
                'collection' => 'tenant_service_probe',
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
