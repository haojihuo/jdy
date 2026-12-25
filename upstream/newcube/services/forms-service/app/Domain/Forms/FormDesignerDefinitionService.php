<?php

namespace App\Domain\Forms;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\Driver\Manager;

/**
 * 表单设计器定义：Mongo 存完整 schema，MySQL 租户库存索引行。
 *
 * 方案 B1：表名/集合名通过 {@see AppObjectNames} 按 system_id 解析；
 * 开关关闭时回退旧名（form_designer_definitions / form_designer_schemas），行为不变。
 */
class FormDesignerDefinitionService
{
    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly TenantMongoWriter $mongoWriter,
        private readonly AppObjectNames $appObjectNames
    ) {}

    /**
     * @param  array<string, mixed>  $schema  已解码的 schema 数组（含 formSchema、fieldSchema）
     * @return array{id: int, mongo_object_id: string, version: int, tenant_mysql: string, tenant_mongodb: string}
     */
    public function store(int $companyId, int $createdBy, int $systemId, int $columnId, array $schema, ?string $formKey = null): array
    {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }

        if ($companyId <= 0) {
            throw new \InvalidArgumentException('company_id is required');
        }

        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }

        FieldCodeGuard::assertUsable(is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : []);
        $schema = \App\Support\FormRichTextValues::cleanDefinition($schema); // jdy2-xa: rich text default

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $mysqlTable = $this->appObjectNames->formDefinitions($systemId);
        $mongoCollection = $this->appObjectNames->mongoFormSchemas($systemId);

        try {
            $this->ensureMysqlTable($conn, $mysqlTable, $systemId);
            \App\Jdy2Counter\CounterGuard::design($companyId, $conn, $systemId, $columnId, $schema); // jdy2-counter: 规则在用的字段不能删

            $title = null;
            if (isset($schema['formSchema']) && is_array($schema['formSchema'])) {
                $title = isset($schema['formSchema']['title']) ? (string) $schema['formSchema']['title'] : null;
            }

            $mongoDoc = [
                'system_id' => $systemId,
                'column_id' => $columnId,
                'schema' => $schema,
                'created_by' => $createdBy,
            ];
            if ($title !== null && $title !== '') {
                $mongoDoc['title'] = $title;
            }

            $mongoObjectId = $this->mongoWriter->insertSchemaDocument($dbName, $mongoDoc, $mongoCollection);

            try {
                $definitionId = (int) DB::connection($conn)->table($mysqlTable)->insertGetId([
                    'system_id' => $systemId,
                    'column_id' => $columnId,
                    'mongo_object_id' => $mongoObjectId,
                    'form_key' => $formKey,
                    'title' => $title,
                    'version' => 1,
                    'status' => 'draft',
                    'created_by' => $createdBy,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (\Throwable $e) {
                $this->mongoWriter->deleteById($dbName, $mongoObjectId, $mongoCollection);
                throw $e;
            }

            return [
                'id' => $definitionId,
                'mongo_object_id' => $mongoObjectId,
                'version' => 1,
                // jdy2-xb: no database name (definition)
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 按 system_id + column_id 取最新一条定义 id（每次保存 insert 新行，id 最大为最新）。
     */
    public function resolveLatestDefinitionId(int $companyId, int $systemId, int $columnId): ?int
    {
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0) {
            throw new \InvalidArgumentException('company_id, system_id and column_id are required');
        }

        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $mysqlTable = $this->appObjectNames->formDefinitions($systemId);

        try {
            $this->ensureMysqlTable($conn, $mysqlTable, $systemId);

            $row = DB::connection($conn)->table($mysqlTable)
                ->where('system_id', $systemId)
                ->where('column_id', $columnId)
                ->orderByDesc('id')
                ->first();

            return $row !== null ? (int) ($row->id ?? 0) : null;
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 获取设计器原始 schema（查看/编辑用）。
     *
     * 入参二选一：
     * - definition_id：从 MySQL 索引表取 mongo_object_id
     * - mongo_object_id：直接按 ObjectId 查 Mongo
     *
     * @return array{definition: array<string, mixed>, schema: array<string, mixed>}
     */
    public function getRawSchema(int $companyId, ?int $definitionId, ?string $mongoObjectId, int $systemId = 0): array
    {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }

        if ($companyId <= 0) {
            throw new \InvalidArgumentException('company_id is required');
        }

        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }

        $hasDef = is_int($definitionId) && $definitionId > 0;
        $hasMongo = is_string($mongoObjectId) && $mongoObjectId !== '';
        if ($hasDef === $hasMongo) {
            throw new \InvalidArgumentException('exactly one of definition_id or mongo_object_id is required');
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $mysqlTable = $this->appObjectNames->formDefinitions($systemId);
        $mongoCollection = $this->appObjectNames->mongoFormSchemas($systemId);

        try {
            $this->ensureMysqlTable($conn, $mysqlTable, $systemId);

            $defRow = null;
            $objectId = $mongoObjectId;

            if ($hasDef) {
                $defRow = DB::connection($conn)->table($mysqlTable)->where('id', $definitionId)->first();
                if ($defRow === null) {
                    throw new \RuntimeException('definition not found');
                }
                $objectId = (string) ($defRow->mongo_object_id ?? '');
                if ($objectId === '') {
                    throw new \RuntimeException('definition missing mongo_object_id');
                }
            }

            if ($defRow === null) {
                $defRow = DB::connection($conn)->table($mysqlTable)->where('mongo_object_id', $objectId)->first();
            }

            $mongoDoc = $this->mongoWriter->findOneById($dbName, $mongoCollection, (string) $objectId);
            if ($mongoDoc === null) {
                throw new \RuntimeException('schema not found');
            }

            $schema = (array) ($mongoDoc['schema'] ?? []);

            $definition = $defRow === null ? [
                'id' => null,
                'system_id' => $mongoDoc['system_id'] ?? null,
                'column_id' => $mongoDoc['column_id'] ?? null,
                'mongo_object_id' => (string) $objectId,
                'form_key' => null,
                'title' => $mongoDoc['title'] ?? null,
                'version' => null,
                'status' => null,
            ] : [
                'id' => (int) ($defRow->id ?? 0),
                'system_id' => (int) ($defRow->system_id ?? 0),
                'column_id' => (int) ($defRow->column_id ?? 0),
                'mongo_object_id' => (string) ($defRow->mongo_object_id ?? $objectId),
                'form_key' => $defRow->form_key ?? null,
                'title' => $defRow->title ?? null,
                'version' => (int) ($defRow->version ?? 0),
                'status' => $defRow->status ?? null,
            ];

            return [
                'definition' => $definition,
                'schema' => $schema,
            ];
        } finally {
            DB::purge($conn);
        }
    }

    private function ensureMysqlTable(string $conn, string $table, int $appId): void
    {
        if (Schema::connection($conn)->hasTable($table)) {
            return;
        }

        $s = (string) $appId;
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s): void {
            $t->id();
            $t->unsignedInteger('system_id');
            $t->unsignedInteger('column_id');
            $t->string('mongo_object_id', 24)->unique();
            $t->string('form_key', 64)->nullable();
            $t->string('title', 255)->nullable();
            $t->unsignedInteger('version')->default(1);
            $t->string('status', 32)->default('draft');
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
            $t->index(['system_id', 'column_id', 'created_at'], 'idx_fd_sys_'.$s);
            $t->index(['form_key', 'version'], 'idx_fd_fkey_'.$s);
        });
    }
}
