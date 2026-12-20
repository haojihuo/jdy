<?php

namespace App\Jdy2History;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\BSON\ObjectId;

/**
 * jdy2 overlay 新增文件（第四波 Z3）：直接读一条记录现在的样子（主表 + 子表行），不套任何权限。
 * 只给留痕中间件在写前 / 写后各读一次用；读不读得到不影响业务（调用方吞掉异常）。
 *
 * 用的都是上游公开的类（TenantConnectionManager、AppObjectNames、TenantMongoWriter），集合 / 表名的解析和
 * FormInstanceService 一样按 X-System-Id 走（应用隔离开关关闭时就是旧的单表 / 单集合）。
 */
class InstanceSnapshotReader
{
    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly TenantMongoWriter $mongo,
        private readonly AppObjectNames $names,
    ) {}

    /**
     * @return array{system_id: int, column_id: int, definition_id: int, definition_mongo_object_id: string, status: string,
     *               created_by: int, root_values: array<string, mixed>,
     *               lines: array<string, list<array{id: string, values: array<string, mixed>}>>|null,
     *               line_counts: array<string, int>}|null
     */
    public function read(int $companyId, int $headerSystemId, string $instanceId, int $maxLines): ?array
    {
        if ($companyId <= 0 || strlen($instanceId) !== 24 || ! ctype_xdigit($instanceId)) {
            return null;
        }
        $db = $this->connections->tenantMysqlDatabaseName($companyId);
        $main = $this->mongo->findOneById($db, $this->names->mongoFormInstances($headerSystemId), $instanceId);
        if ($main === null) {
            return null;
        }
        $linesColl = $this->names->mongoFormInstanceLines($headerSystemId);
        $filter = ['instance_id' => new ObjectId($instanceId)];

        $counts = [];
        foreach ($this->mongo->aggregate($db, $linesColl, [
            ['$match' => $filter],
            ['$group' => ['_id' => '$subform_field_id', 'n' => ['$sum' => 1]]],
        ]) as $row) {
            $counts[(string) ($row['_id'] ?? '')] = (int) ($row['n'] ?? 0);
        }

        $lines = null;
        if (array_sum($counts) <= $maxLines) {
            $lines = [];
            $rows = array_sum($counts) > 0
                ? $this->mongo->findLimitedSorted($db, $linesColl, $filter, ['subform_field_id' => 1, 'line_no' => 1, '_id' => 1], $maxLines)
                : [];
            foreach ($rows as $row) {
                $sf = (string) ($row['subform_field_id'] ?? '');
                if ($sf === '') {
                    continue;
                }
                $lines[$sf][] = [
                    'id' => (string) ($row['_id'] ?? ''),
                    'values' => is_array($row['values'] ?? null) ? $row['values'] : [],
                ];
            }
        }

        return [
            'system_id' => (int) ($main['system_id'] ?? 0),
            'column_id' => (int) ($main['column_id'] ?? 0),
            'definition_id' => (int) ($main['definition_id'] ?? 0),
            'definition_mongo_object_id' => (string) ($main['definition_mongo_object_id'] ?? ''),
            'status' => (string) ($main['status'] ?? ''),
            'created_by' => (int) ($main['created_by'] ?? 0),
            'root_values' => is_array($main['root_values'] ?? null) ? $main['root_values'] : [],
            'lines' => $lines,
            'line_counts' => $counts,
        ];
    }

    /** 记录的创建人（只读主单一个字段；读不到返回 0） */
    public function createdBy(int $companyId, int $headerSystemId, string $instanceId): int
    {
        if ($companyId <= 0 || strlen($instanceId) !== 24 || ! ctype_xdigit($instanceId)) {
            return 0;
        }
        try {
            $main = $this->mongo->findOneById(
                $this->connections->tenantMysqlDatabaseName($companyId),
                $this->names->mongoFormInstances($headerSystemId),
                $instanceId
            );
        } catch (\Throwable) {
            return 0;
        }

        return (int) ($main['created_by'] ?? 0);
    }

    /**
     * 这个栏目「最新」的字段定义（扁平 fieldSchema）。展示用的标题、类型都按最新定义；
     * 栏目下还没有定义时退回记录自己的那一版。取不到返回 []。
     *
     * @return array<int, array<string, mixed>>
     */
    public function latestFieldSchema(int $companyId, int $headerSystemId, int $systemId, int $columnId, string $fallbackMongoId = ''): array
    {
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $mongoId = '';
        try {
            $this->connections->configureMysql($companyId);
            $table = $this->names->formDefinitions($headerSystemId);
            if (Schema::connection($conn)->hasTable($table)) {
                $mongoId = (string) (DB::connection($conn)->table($table)
                    ->where('system_id', $systemId)->where('column_id', $columnId)
                    ->orderByDesc('id')->value('mongo_object_id') ?? '');
            }
        } finally {
            DB::purge($conn);
        }
        if ($mongoId === '') {
            $mongoId = $fallbackMongoId;
        }
        if (strlen($mongoId) !== 24 || ! ctype_xdigit($mongoId)) {
            return [];
        }
        $doc = $this->mongo->findOneById(
            $this->connections->tenantMysqlDatabaseName($companyId),
            $this->names->mongoFormSchemas($headerSystemId),
            $mongoId
        );
        $fs = is_array($doc) ? ($doc['schema']['fieldSchema'] ?? null) : null;

        return is_array($fs) ? array_values(array_filter($fs, 'is_array')) : [];
    }
}
