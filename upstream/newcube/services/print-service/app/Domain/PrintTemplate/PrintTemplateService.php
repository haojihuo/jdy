<?php

namespace App\Domain\PrintTemplate;

use App\Domain\PrintTemplate\Exceptions\InvalidTemplateDataException;
use App\Domain\PrintTemplate\Exceptions\PrintTemplateNotFoundException;
use App\Domain\PrintTemplate\Exceptions\TenantStorageUnavailableException;
use App\Infrastructure\Mongo\TenantMongoStore;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use MongoDB\Driver\Manager;

/**
 * 打印模板：Mongo 存完整模板 JSON，MySQL 租户库存索引行（软删除）。
 *
 * 创建采用双向补偿：Mongo 先写 → MySQL 失败回删 Mongo → 回写 mysql_id 失败则删 MySQL 行并回删 Mongo。
 */
class PrintTemplateService
{
    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly TenantMongoStore $mongoWriter,
        private readonly AppObjectNames $appObjectNames
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function list(int $companyId, int $systemId, int $columnId): array
    {
        $this->assertEnabled($companyId);
        $this->assertSystemId($systemId);

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $mysqlTable = $this->appObjectNames->printTemplates($systemId);

        try {
            return $this->runStorage(function () use ($conn, $mysqlTable, $systemId, $columnId): array {
                $this->ensureMysqlTable($conn, $mysqlTable, $systemId);

                $rows = DB::connection($conn)->table($mysqlTable)
                    ->whereNull('deleted_at')
                    ->where('system_id', $systemId)
                    ->where('column_id', $columnId)
                    ->orderByDesc('id')
                    ->get();

                return $rows->map(fn ($row) => $this->mapIndexRow($row))->all();
            });
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * @return array{template: array<string, mixed>, data: array<string, mixed>}
     */
    public function show(int $companyId, int $id, int $systemId): array
    {
        $this->assertEnabled($companyId);
        $this->assertSystemId($systemId);
        $this->assertMongoEnabled();

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $mysqlTable = $this->appObjectNames->printTemplates($systemId);
        $mongoCollection = $this->appObjectNames->mongoPrintTemplates($systemId);

        try {
            return $this->runStorage(function () use ($conn, $mysqlTable, $systemId, $id, $dbName, $mongoCollection): array {
                $this->ensureMysqlTable($conn, $mysqlTable, $systemId);

                $row = DB::connection($conn)->table($mysqlTable)
                    ->whereNull('deleted_at')
                    ->where('id', $id)
                    ->where('system_id', $systemId)
                    ->first();
                if ($row === null) {
                    throw new PrintTemplateNotFoundException;
                }

                $objectId = (string) ($row->mongo_object_id ?? '');
                if ($objectId === '') {
                    throw new TenantStorageUnavailableException('template missing mongo_object_id');
                }

                $mongoDoc = $this->mongoWriter->findOneById($dbName, $mongoCollection, $objectId);
                if ($mongoDoc === null) {
                    throw new PrintTemplateNotFoundException('template document not found');
                }

                unset($mongoDoc['_id'], $mongoDoc['created_at'], $mongoDoc['updated_at']);

                return [
                    'template' => $this->mapIndexRow($row),
                    'data' => $mongoDoc,
                ];
            });
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * @param  array<string, mixed>  $templateData
     * @return array{id: int, mongo_object_id: string}
     */
    public function store(int $companyId, int $createdBy, int $systemId, int $columnId, string $name, array $templateData): array
    {
        $this->assertEnabled($companyId);
        $this->assertSystemId($systemId);
        $this->assertMongoEnabled();

        if ($columnId <= 0) {
            throw new InvalidTemplateDataException(__('common.print_column_required'));
        }
        if (trim($name) === '') {
            throw new InvalidTemplateDataException('name is required');
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $mysqlTable = $this->appObjectNames->printTemplates($systemId);
        $mongoCollection = $this->appObjectNames->mongoPrintTemplates($systemId);

        try {
            return $this->runStorage(function () use (
                $conn,
                $mysqlTable,
                $systemId,
                $columnId,
                $dbName,
                $mongoCollection,
                $templateData,
                $createdBy,
                $name
            ): array {
                $this->ensureMysqlTable($conn, $mysqlTable, $systemId);

                $mongoDoc = array_merge($templateData, [
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                    'created_by' => $createdBy,
                ]);

                $mongoObjectId = $this->mongoWriter->insertDocument($dbName, $mongoCollection, $mongoDoc);

                try {
                    $existingCount = DB::connection($conn)->table($mysqlTable)
                        ->whereNull('deleted_at')
                        ->where('system_id', $systemId)
                        ->where('column_id', $columnId)
                        ->count();

                    $templateId = (int) DB::connection($conn)->table($mysqlTable)->insertGetId([
                        'system_id' => $systemId,
                        'column_id' => $columnId,
                        'name' => $name,
                        'mongo_object_id' => $mongoObjectId,
                        'is_default' => $existingCount === 0 ? 1 : 0,
                        'created_by' => $createdBy > 0 ? $createdBy : null,
                        'created_at' => now(),
                        'updated_at' => now(),
                        'deleted_at' => null,
                    ]);
                } catch (\Throwable $e) {
                    $this->compensateDeleteMongo($dbName, $mongoCollection, $mongoObjectId, $e);
                    throw $e;
                }

                try {
                    $this->mongoWriter->updateById($dbName, $mongoCollection, $mongoObjectId, [
                        'mysql_id' => $templateId,
                    ]);
                } catch (\Throwable $e) {
                    // MySQL 已写入、回写 mysql_id 失败：双向清理，避免孤立数据
                    $this->compensateDeleteMysql($conn, $mysqlTable, $templateId, $mongoObjectId, $e);
                    $this->compensateDeleteMongo($dbName, $mongoCollection, $mongoObjectId, $e);
                    throw new TenantStorageUnavailableException(
                        'failed to link mysql_id on mongo document: '.$e->getMessage()
                    );
                }

                return [
                    'id' => $templateId,
                    'mongo_object_id' => $mongoObjectId,
                ];
            });
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * @param  array<string, mixed>  $templateData
     */
    public function update(int $companyId, int $id, int $systemId, string $name, array $templateData): void
    {
        $this->assertEnabled($companyId);
        $this->assertSystemId($systemId);
        $this->assertMongoEnabled();

        if (trim($name) === '') {
            throw new InvalidTemplateDataException('name is required');
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $mysqlTable = $this->appObjectNames->printTemplates($systemId);
        $mongoCollection = $this->appObjectNames->mongoPrintTemplates($systemId);

        try {
            $this->runStorage(function () use ($conn, $mysqlTable, $systemId, $id, $dbName, $mongoCollection, $name, $templateData, $companyId): void {
                $this->ensureMysqlTable($conn, $mysqlTable, $systemId);

                $row = DB::connection($conn)->table($mysqlTable)
                    ->whereNull('deleted_at')
                    ->where('id', $id)
                    ->where('system_id', $systemId)
                    ->first();
                if ($row === null) {
                    throw new PrintTemplateNotFoundException;
                }

                $objectId = (string) ($row->mongo_object_id ?? '');
                if ($objectId === '') {
                    throw new TenantStorageUnavailableException('template missing mongo_object_id');
                }

                $snapshot = $this->mongoWriter->findOneRawById($dbName, $mongoCollection, $objectId);
                if ($snapshot === null) {
                    throw new PrintTemplateNotFoundException('template document not found');
                }

                unset($snapshot['_id']);

                $this->mongoWriter->updateById($dbName, $mongoCollection, $objectId, $templateData);

                try {
                    DB::connection($conn)->table($mysqlTable)->where('id', $id)->update([
                        'name' => $name,
                        'updated_at' => now(),
                    ]);
                } catch (\Throwable $e) {
                    try {
                        $this->mongoWriter->replaceById($dbName, $mongoCollection, $objectId, $snapshot);
                    } catch (\Throwable $restoreError) {
                        Log::error('print template update compensation failed', [
                            'company_id' => $companyId,
                            'template_id' => $id,
                            'mongo_object_id' => $objectId,
                            'mysql_error' => $e->getMessage(),
                            'restore_error' => $restoreError->getMessage(),
                        ]);
                        throw new TenantStorageUnavailableException(
                            'mysql update failed and mongo restore failed'
                        );
                    }
                    throw $e;
                }
            });
        } finally {
            DB::purge($conn);
        }
    }

    public function destroy(int $companyId, int $id, int $systemId): void
    {
        $this->assertEnabled($companyId);
        $this->assertSystemId($systemId);

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $mysqlTable = $this->appObjectNames->printTemplates($systemId);

        try {
            $this->runStorage(function () use ($conn, $mysqlTable, $systemId, $id): void {
                $this->ensureMysqlTable($conn, $mysqlTable, $systemId);

                $row = DB::connection($conn)->table($mysqlTable)
                    ->whereNull('deleted_at')
                    ->where('id', $id)
                    ->where('system_id', $systemId)
                    ->first();
                if ($row === null) {
                    throw new PrintTemplateNotFoundException;
                }

                // 软删除：Mongo 文档保留，避免双写一致性问题
                $affected = DB::connection($conn)->table($mysqlTable)
                    ->where('id', $id)
                    ->whereNull('deleted_at')
                    ->update([
                        'deleted_at' => now(),
                        'updated_at' => now(),
                    ]);

                if ($affected < 1) {
                    throw new PrintTemplateNotFoundException;
                }
            });
        } finally {
            DB::purge($conn);
        }
    }

    public function setDefault(int $companyId, int $id, int $systemId): void
    {
        $this->assertEnabled($companyId);
        $this->assertSystemId($systemId);

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $mysqlTable = $this->appObjectNames->printTemplates($systemId);

        try {
            $this->runStorage(function () use ($conn, $mysqlTable, $systemId, $id): void {
                $this->ensureMysqlTable($conn, $mysqlTable, $systemId);

                $row = DB::connection($conn)->table($mysqlTable)
                    ->whereNull('deleted_at')
                    ->where('id', $id)
                    ->where('system_id', $systemId)
                    ->first();
                if ($row === null) {
                    throw new PrintTemplateNotFoundException;
                }

                DB::connection($conn)->transaction(function () use ($conn, $mysqlTable, $row, $id): void {
                    DB::connection($conn)->table($mysqlTable)
                        ->whereNull('deleted_at')
                        ->where('system_id', $row->system_id)
                        ->where('column_id', $row->column_id)
                        ->update(['is_default' => 0, 'updated_at' => now()]);

                    DB::connection($conn)->table($mysqlTable)
                        ->where('id', $id)
                        ->whereNull('deleted_at')
                        ->update(['is_default' => 1, 'updated_at' => now()]);
                });
            });
        } finally {
            DB::purge($conn);
        }
    }

    private function assertEnabled(int $companyId): void
    {
        if (! config('tenant.enabled')) {
            throw new TenantStorageUnavailableException('tenant mode disabled for this service');
        }
        if ($companyId <= 0) {
            throw new InvalidTemplateDataException(__('api.missing_company_id'));
        }
    }

    private function assertSystemId(int $systemId): void
    {
        if ($systemId <= 0) {
            throw new InvalidTemplateDataException('system_id is required (header X-System-Id)');
        }
    }

    private function assertMongoEnabled(): void
    {
        if (! (bool) config('tenant.mongodb_enabled', true)
            || ($this->mongoWriter instanceof TenantMongoWriter && ! class_exists(Manager::class))) {
            throw new TenantStorageUnavailableException('mongodb extension not installed or mongodb disabled');
        }
    }

    /**
     * 将底层 MySQL/Mongo 异常统一转为 503 语义；业务异常原样抛出。
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function runStorage(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (PrintTemplateNotFoundException|InvalidTemplateDataException|TenantStorageUnavailableException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new TenantStorageUnavailableException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function mapIndexRow(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'system_id' => (int) $row->system_id,
            'column_id' => (int) $row->column_id,
            'name' => $row->name,
            'is_default' => (bool) $row->is_default,
            'created_by' => $row->created_by ? (int) $row->created_by : null,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ];
    }

    private function compensateDeleteMongo(string $dbName, string $collection, ?string $mongoObjectId, \Throwable $cause): void
    {
        if ($mongoObjectId === null || $mongoObjectId === '') {
            return;
        }

        try {
            $this->mongoWriter->deleteById($dbName, $mongoObjectId, $collection);
        } catch (\Throwable $e) {
            Log::error('print template mongo compensation delete failed', [
                'mongo_object_id' => $mongoObjectId,
                'collection' => $collection,
                'database' => $dbName,
                'cause' => $cause->getMessage(),
                'compensation_error' => $e->getMessage(),
            ]);
            throw new TenantStorageUnavailableException(
                'mongo compensation failed; orphan may remain: '.$mongoObjectId
            );
        }
    }

    private function compensateDeleteMysql(string $conn, string $table, ?int $templateId, string $mongoObjectId, \Throwable $cause): void
    {
        if ($templateId === null || $templateId <= 0) {
            return;
        }

        try {
            DB::connection($conn)->table($table)->where('id', $templateId)->delete();
        } catch (\Throwable $e) {
            Log::error('print template mysql compensation delete failed', [
                'template_id' => $templateId,
                'mongo_object_id' => $mongoObjectId,
                'table' => $table,
                'cause' => $cause->getMessage(),
                'compensation_error' => $e->getMessage(),
            ]);
            throw new TenantStorageUnavailableException(
                'mysql compensation failed; orphan may remain: mysql_id='.$templateId.' mongo_id='.$mongoObjectId
            );
        }
    }

    /** @var array<string, true> "$conn|$table" → 已确认存在，避免每次 hasTable 打 information_schema */
    private static array $mysqlTablesReady = [];

    private function ensureMysqlTable(string $conn, string $table, int $appId): void
    {
        $cacheKey = $conn.'|'.$table;
        if (isset(self::$mysqlTablesReady[$cacheKey])) {
            return;
        }

        if (Schema::connection($conn)->hasTable($table)) {
            self::$mysqlTablesReady[$cacheKey] = true;

            return;
        }

        $s = (string) $appId;
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s): void {
            $t->id();
            $t->unsignedInteger('system_id');
            $t->unsignedInteger('column_id');
            $t->string('name', 128);
            $t->string('mongo_object_id', 24);
            $t->tinyInteger('is_default')->default(0);
            $t->unsignedBigInteger('created_by')->nullable();
            $t->timestamps();
            $t->softDeletes();
            $t->index(['system_id', 'column_id'], 'idx_pt_sys_col_'.$s);
        });
        self::$mysqlTablesReady[$cacheKey] = true;
    }
}
