<?php

namespace App\Market;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Manager;

/**
 * jdy2-market: MG —— 应用市场内部口在企业库里读写表单记录的地方（overlay 新增文件）。只给 MarketInstancesController 用。
 *
 * 存储照上游：正文在企业的 Mongo 库（与 MySQL 企业库同名），MySQL 企业库里有一张索引表（system_<id>_form_instances 或旧的共用表）。
 * 只用上游的公开类（TenantConnectionManager、AppObjectNames、TenantMongoWriter），不改上游文件。
 *
 * 为什么不走上游 FormInstanceService：
 *   - 数据迁移（bulk-patch）要改的恰恰是只读字段和流程锁住的单据，updateInstance 两样都会拦；它还会整份读改写 root_values、
 *     可能启动审批、推消息，迁移都不该做（同 DocgenRecordWriter 的理由）。
 *   - 示例数据（demo-seed）不能给企业真实成员推消息、不能占流水号、不能启动审批；store() 三样都会做。
 * 所以这里只做最小的事：切到企业库 → 核对定义、记录在这个栏目里 → 只改给定的键 / 写一条主单和索引行。
 *
 * 字段：只认表单定义 fieldSchema 里主表（不在子表里）的字段 code；子表字段整张表按子表字段 id 写（只在示例数据里）。
 * 值不做类型归一（迁移脚本 / 示例数据由 kit 按字段类型生成），只要求是 JSON 能表示的值。
 */
class MarketInstanceStore
{
    private const STATUS_DELETED = 'deleted';

    private const STATUS_WRITING = 'writing';

    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly TenantMongoWriter $mongo,
        private readonly AppObjectNames $names,
    ) {}

    /**
     * 解析写入范围：给 definition_id 就用它（必须属于这个系统，给了 column_id 还必须属于这个栏目）；
     * 只给 column_id 就用这个栏目最新的一版定义。
     *
     * @return array{definition_id: int, column_id: int, mongo_object_id: string, fields: array<string, string>, subforms: array<string, true>, ids: array<string, string>, schema: array<int, array<string, mixed>>}
     *                                                                                                                              fields = 主表字段存储键 => 类型；subforms = 子表字段 id；ids = 字段 id（fld_x）=> 存储键
     *
     * @throws MarketRejected
     */
    public function scope(int $companyId, int $systemId, ?int $definitionId, ?int $columnId): array
    {
        $this->assertReady();

        return $this->withTenant($companyId, function (string $conn, string $dbName) use ($systemId, $definitionId, $columnId): array {
            $q = DB::connection($conn)->table($this->names->formDefinitions($systemId))->where('system_id', $systemId);
            if ($definitionId !== null) {
                $q->where('id', $definitionId);
            }
            if ($columnId !== null) {
                $q->where('column_id', $columnId);
            }
            $def = $q->orderByDesc('id')->first();
            if ($def === null) {
                throw new MarketRejected(404, 'NOT_FOUND', '表单定义不在这个系统 / 栏目里');
            }
            $mongoObjectId = (string) ($def->mongo_object_id ?? '');
            $doc = strlen($mongoObjectId) === 24 ? $this->mongo->findOneById($dbName, $this->names->mongoFormSchemas($systemId), $mongoObjectId) : null;
            $fieldSchema = is_array($doc) && is_array($doc['schema'] ?? null) ? ($doc['schema']['fieldSchema'] ?? null) : null;
            if (! is_array($fieldSchema) || $fieldSchema === []) {
                throw new MarketRejected(422, 'VALIDATION_FAILED', '读不到表单定义的字段', ['errors' => ['definition_id' => ['schema missing']]]);
            }
            [$fields, $subforms, $ids] = self::rootFields($fieldSchema);

            return [
                'definition_id' => (int) $def->id,
                'column_id' => (int) $def->column_id,
                'mongo_object_id' => $mongoObjectId,
                'fields' => $fields,
                'subforms' => $subforms,
                'ids' => $ids,
                'schema' => $fieldSchema,
            ];
        });
    }

    /**
     * 读这些记录现在的主表值。不在这个栏目、已删除、正在写入中的记录不返回（调用方据此报 missing）。
     *
     * @param  list<string>  $ids
     * @return array<string, array<string, mixed>>  记录号 => root_values
     */
    public function readRoots(int $companyId, int $systemId, int $columnId, array $ids): array
    {
        $this->assertReady();

        return $this->withTenant($companyId, function (string $conn, string $dbName) use ($systemId, $columnId, $ids): array {
            $indexTable = $this->names->formInstancesIndex($systemId);
            if ($ids === [] || ! Schema::connection($conn)->hasTable($indexTable)) {
                return [];
            }
            $alive = DB::connection($conn)->table($indexTable)
                ->where('system_id', $systemId)->where('column_id', $columnId)
                ->whereIn('mongo_instance_id', $ids)
                ->whereNotIn('status', [self::STATUS_DELETED, self::STATUS_WRITING])
                ->pluck('mongo_instance_id')->map(fn ($v) => (string) $v)->all();
            $docs = $this->mongo->findManyByIds($dbName, $this->names->mongoFormInstances($systemId), $alive);
            $out = [];
            foreach ($docs as $id => $doc) {
                if ((int) ($doc['system_id'] ?? 0) !== $systemId || (int) ($doc['column_id'] ?? 0) !== $columnId
                    || (string) ($doc['status'] ?? '') === self::STATUS_DELETED) {
                    continue;
                }
                $rv = $doc['root_values'] ?? [];
                $out[(string) $id] = is_array($rv) ? $rv : [];
            }

            return $out;
        });
    }

    /**
     * 按索引表自增 id 往后翻页读一个栏目的记录（不含已删除、写入中的）。kit 的 MigrationPort::listInstances、DemoDataPort::listInstances 用。
     *
     * @return array{items: list<array{id: string, root_values: array<string, mixed>, subform_values?: array<string, list<array<string, mixed>>>}>, next: ?string}
     *                                                                                                                                                         next = 下一页游标（最后一条的索引行 id），没有了是 null
     */
    public function listPage(int $companyId, int $systemId, int $columnId, int $after, int $limit, bool $withLines): array
    {
        $this->assertReady();

        return $this->withTenant($companyId, function (string $conn, string $dbName) use ($systemId, $columnId, $after, $limit, $withLines): array {
            $indexTable = $this->names->formInstancesIndex($systemId);
            if (! Schema::connection($conn)->hasTable($indexTable)) {
                return ['items' => [], 'next' => null];
            }
            $rows = DB::connection($conn)->table($indexTable)
                ->where('system_id', $systemId)->where('column_id', $columnId)
                ->whereNotIn('status', [self::STATUS_DELETED, self::STATUS_WRITING])
                ->where('id', '>', $after)->orderBy('id')->limit($limit + 1)->get(['id', 'mongo_instance_id']);
            $more = $rows->count() > $limit;
            $rows = $rows->take($limit)->values();
            $ids = $rows->pluck('mongo_instance_id')->map(fn ($v) => (string) $v)->all();
            $docs = $this->mongo->findManyByIds($dbName, $this->names->mongoFormInstances($systemId), $ids);
            $lines = [];
            if ($withLines && $ids !== []) {
                $oids = array_map(static fn (string $h) => new ObjectId($h), array_values(array_filter($ids, static fn ($h) => strlen($h) === 24 && ctype_xdigit($h))));
                $found = $this->mongo->findPaged($dbName, $this->names->mongoFormInstanceLines($systemId), ['instance_id' => ['$in' => $oids]], ['instance_id' => 1, 'line_no' => 1], 0, 50000);
                foreach ($found as $l) {
                    $lines[(string) ($l['instance_id'] ?? '')][(string) ($l['subform_field_id'] ?? '')][] = is_array($l['values'] ?? null) ? $l['values'] : [];
                }
            }
            $items = [];
            foreach ($ids as $id) {
                $doc = $docs[$id] ?? null;
                if ($doc === null || (string) ($doc['status'] ?? '') === self::STATUS_DELETED || (int) ($doc['column_id'] ?? 0) !== $columnId) {
                    continue;
                }
                $item = ['id' => $id, 'root_values' => is_array($doc['root_values'] ?? null) ? $doc['root_values'] : []];
                if ($withLines) {
                    $item['subform_values'] = $lines[$id] ?? [];
                }
                $items[] = $item;
            }

            return ['items' => $items, 'next' => $more && $rows->isNotEmpty() ? (string) $rows->last()->id : null];
        });
    }

    /**
     * 只改一条记录主表的这几个键（点路径，别的字段不受影响），并让索引行的修改时间 / 版本号前进，
     * 这样同时开着编辑页的人保存时会收到「已被他人修改」，不会把迁移结果盖回去。
     *
     * @param  array<string, mixed>  $set  字段 code => 新值
     */
    public function writeRoots(int $companyId, int $systemId, int $columnId, string $instanceId, array $set): void
    {
        $this->assertReady();
        if ($set === []) {
            return;
        }
        $this->withTenant($companyId, function (string $conn, string $dbName) use ($companyId, $systemId, $columnId, $instanceId, $set): void {
            $indexTable = $this->names->formInstancesIndex($systemId);
            $idx = DB::connection($conn)->table($indexTable)
                ->where('system_id', $systemId)->where('column_id', $columnId)->where('mongo_instance_id', $instanceId)->first();
            if ($idx === null || in_array((string) $idx->status, [self::STATUS_DELETED, self::STATUS_WRITING], true)) {
                throw new MarketRejected(404, 'NOT_FOUND', '记录不存在或已删除', ['instance_id' => $instanceId]);
            }
            $set = \App\Jdy2Counter\CounterWrites::without($companyId, $conn, $systemId, $columnId, $set); // jdy2-counter: 由系统加减的数不改
            if ($set === []) {
                return;
            }
            $coll = $this->names->mongoFormInstances($systemId);
            $main = $this->mongo->findOneById($dbName, $coll, $instanceId);
            $existing = is_array($main['root_values'] ?? null) ? $main['root_values'] : [];
            if ($existing === [] || array_is_list($existing)) {
                // 主表一个值都没有时 root_values 可能存成了空数组，按点路径写不进去：整个换成对象
                $update = ['root_values' => (object) $set];
            } else {
                $update = [];
                foreach ($set as $code => $value) {
                    $update['root_values.'.$code] = $value;
                }
            }
            $mysql = ['updated_at' => now()];
            if (property_exists($idx, 'version')) {
                $mysql['version'] = DB::raw('`version` + 1');
            }
            $touch = static fn () => DB::connection($conn)->table($indexTable)->where('id', (int) $idx->id)->update($mysql);
            // jdy2-counter: 改到规则用的数量或条件，和页面保存一样补差额
            if (! $this->counted($companyId, $conn, $dbName, $systemId, $instanceId, (array) $main, (string) ($main['status'] ?? ''), array_merge($existing, $set), $update, ['table' => $indexTable, 'id' => (int) $idx->id, 'version' => property_exists($idx, 'version')], $touch)) {
                $this->mongo->updateById($dbName, $coll, $instanceId, $update);
                $touch();
            }
        });
    }

    /**
     * 写一批示例数据（状态 submitted 或 draft），每条主单带 market_demo_tag，便于卸载时按标签找回。
     * 不推消息、不占流水号、不启动审批（理由见类注释）。中途失败：已写的照样返回（调用方要登记它们，清空时能删掉）。
     *
     * @param  array{definition_id: int, column_id: int, mongo_object_id: string}  $scope
     * @param  list<array{data: array<string, mixed>, subforms?: array<string, list<array<string, mixed>>>}>  $rows
     * @param  callable(string): void  $onInserted  每写成一条调一次（调用方当场登记，进程中途死掉也不丢）
     */
    public function insertDemo(int $companyId, int $systemId, array $scope, int $createdBy, string $status, string $tag, array $rows, callable $onInserted): void
    {
        $this->assertReady();
        $this->withTenant($companyId, function (string $conn, string $dbName) use ($companyId, $systemId, $scope, $createdBy, $status, $tag, $rows, $onInserted): void {
            $indexTable = $this->names->formInstancesIndex($systemId);
            $this->ensureIndexTable($conn, $indexTable, $systemId);
            $coll = $this->names->mongoFormInstances($systemId);
            $linesColl = $this->names->mongoFormInstanceLines($systemId);
            foreach ($rows as $row) {
                $oid = new ObjectId;
                $hex = (string) $oid;
                $now = now();
                // 先占索引行（writing）再写 Mongo，和 overlay 的 Z-088 同一个顺序：中途断了留下的是 writing 行，对账命令能收拾
                $idxId = DB::connection($conn)->table($indexTable)->insertGetId([
                    'definition_id' => $scope['definition_id'], 'mongo_instance_id' => $hex, 'system_id' => $systemId,
                    'column_id' => $scope['column_id'], 'status' => self::STATUS_WRITING, 'created_by' => $createdBy,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                $onInserted($hex);
                $written = $this->mongo->insertDocument($dbName, $coll, [
                    '_id' => $oid,
                    'definition_id' => $scope['definition_id'],
                    'definition_mongo_object_id' => $scope['mongo_object_id'],
                    'system_id' => $systemId,
                    'column_id' => $scope['column_id'],
                    'form_key' => null,
                    'status' => $status,
                    'root_values' => (object) $row['data'],
                    'created_by' => $createdBy,
                    'market_demo_tag' => $tag,
                ]);
                if ($written !== $hex) {
                    // TenantMongoWriter 上「认调用方给的 _id」那处 overlay 补丁没打上：以实际写入的 id 为准，占位行和登记都跟过去
                    DB::connection($conn)->table($indexTable)->where('id', $idxId)->update(['mongo_instance_id' => $written]);
                    $onInserted($written);
                    $oid = new ObjectId($written);
                }
                foreach (($row['subforms'] ?? []) as $subformId => $lines) {
                    $lineNo = 0;
                    foreach ($lines as $line) {
                        $this->mongo->insertDocument($dbName, $linesColl, [
                            'instance_id' => $oid, 'subform_field_id' => (string) $subformId, 'line_no' => ++$lineNo,
                            'values' => (object) $line, 'created_by' => $createdBy,
                        ]);
                    }
                }
                DB::connection($conn)->table($indexTable)->where('id', $idxId)->update(['status' => $status, 'updated_at' => now()]);
                app(\App\Jdy2Counter\CounterRules::class)->opened($companyId, $conn, $systemId, (int) $scope['column_id'], (string) $oid, $row['data'], $createdBy); // jdy2-counter: 示例里填的数当起点
            }
        });
    }

    /**
     * 软删示例数据（和上游删除记录一样：Mongo 主单、索引行都置 deleted，数据还在）。
     * 只删主单上 market_demo_tag 等于这个标签的：登记表万一记错了 id，也删不到企业自己的记录。
     *
     * @param  list<string>  $ids
     * @return list<string>  真的删掉的（含本来就已删除的）
     */
    public function softDeleteDemo(int $companyId, int $systemId, array $ids, string $tag): array
    {
        $this->assertReady();

        return $this->withTenant($companyId, function (string $conn, string $dbName) use ($companyId, $systemId, $ids, $tag): array {
            $indexTable = $this->names->formInstancesIndex($systemId);
            if ($ids === [] || ! Schema::connection($conn)->hasTable($indexTable)) {
                return [];
            }
            $coll = $this->names->mongoFormInstances($systemId);
            $docs = $this->mongo->findManyByIds($dbName, $coll, $ids);
            $done = [];
            foreach ($ids as $id) {
                $doc = $docs[$id] ?? null;
                if ($doc === null) {
                    // 主单没写进去（中途断了）：只剩 writing 的索引行，一并置删除
                    DB::connection($conn)->table($indexTable)->where('mongo_instance_id', $id)->where('status', self::STATUS_WRITING)
                        ->update(['status' => self::STATUS_DELETED, 'updated_at' => now()]);
                    $done[] = $id;

                    continue;
                }
                if ((string) ($doc['market_demo_tag'] ?? '') !== $tag || (int) ($doc['system_id'] ?? 0) !== $systemId) {
                    continue;
                }
                $touch = static fn () => DB::connection($conn)->table($indexTable)->where('mongo_instance_id', $id)->where('system_id', $systemId)
                    ->update(['status' => self::STATUS_DELETED, 'updated_at' => now()]);
                $idxId = (int) DB::connection($conn)->table($indexTable)->where('mongo_instance_id', $id)->where('system_id', $systemId)->value('id');
                // jdy2-counter: 示例单子本身不计数；有人拿它改过、重新提交过的，删掉要退
                if ((string) ($doc['status'] ?? '') === self::STATUS_DELETED || ! $this->counted($companyId, $conn, $dbName, $systemId, $id, $doc, self::STATUS_DELETED, (array) ($doc['root_values'] ?? []),
                    ['status' => self::STATUS_DELETED], ['table' => $indexTable, 'id' => $idxId, 'status' => self::STATUS_DELETED], $touch, 'delete')) {
                    (string) ($doc['status'] ?? '') === self::STATUS_DELETED || $this->mongo->updateById($dbName, $coll, $id, ['status' => self::STATUS_DELETED]);
                    $touch();
                }
                $done[] = $id;
            }

            return $done;
        });
    }

    /**
     * fieldSchema → 主表字段 code => 类型、子表字段 id 集合。规则照 DocgenRecordWriter::writableByCode（parentId 链上有子表就不是主表字段）。
     *
     * @param  array<int, mixed>  $fieldSchema
     * @return array{0: array<string, string>, 1: array<string, true>, 2: array<string, string>}  存储键 => 类型；子表 id；字段 id => 存储键
     */
    public static function rootFields(array $fieldSchema): array
    {
        $byId = [];
        foreach ($fieldSchema as $field) {
            if (is_array($field) && trim((string) ($field['id'] ?? '')) !== '') {
                $byId[trim((string) $field['id'])] = $field;
            }
        }
        $fields = [];
        $subforms = [];
        $ids = [];
        foreach ($byId as $id => $field) {
            $type = (string) ($field['type'] ?? '');
            if ($type === 'subform') {
                $subforms[$id] = true;

                continue;
            }
            if (self::underSubform($field, $byId)) {
                continue;
            }
            // root_values 的键：上游前端优先用 code（FormReadonlyValueGuard::fieldKeys），没有 code 的老字段才用字段 id
            $code = trim((string) ($field['code'] ?? ''));
            $key = $code !== '' ? $code : $id;
            if (in_array($type, ['tabs', 'tab', 'group', 'divider', 'description', 'grid', 'row', 'col', 'container'], true) && $code === '') {
                continue;   // 纯布局容器，没有值
            }
            $fields[$key] = $type;
            $ids[$id] = $key;
        }

        return [$fields, $subforms, $ids];
    }

    /** @param array<string, array<string, mixed>> $byId */
    private static function underSubform(array $field, array $byId): bool
    {
        $guard = 0;
        $parentId = trim((string) ($field['parentId'] ?? ''));
        while ($parentId !== '' && isset($byId[$parentId]) && $guard++ < 32) {
            if ((string) ($byId[$parentId]['type'] ?? '') === 'subform') {
                return true;
            }
            $parentId = trim((string) ($byId[$parentId]['parentId'] ?? ''));
        }

        return false;
    }

    /** jdy2-counter: 走加减的写法；false = 和加减没关系 */
    private function counted(int $companyId, string $conn, string $dbName, int $systemId, string $id, array $main, string $after, array $root, array $set, array $index, \Closure $touch, string $reason = 'edit'): bool
    {
        try {
            return \App\Jdy2Counter\CounterWrites::run($companyId, $conn, $dbName, $this->names->mongoFormInstances($systemId), $id, 0, $main, $after, $root, function () use ($dbName, $systemId, $id): array {
                $out = [];
                foreach ($this->mongo->findPaged($dbName, $this->names->mongoFormInstanceLines($systemId), ['instance_id' => new ObjectId($id)], ['subform_field_id' => 1, 'line_no' => 1], 0, 50000) as $l) {
                    $out[(string) ($l['subform_field_id'] ?? '')][] = (array) ($l['values'] ?? []);
                }

                return $out;
            }, $set, $index, $touch, null, $reason);
        } catch (\App\Jdy2Counter\CounterRejected $e) {
            throw new MarketRejected($e->status(), $e->reason, $e->getMessage(), ['instance_id' => $id]);
        }
    }

    private function assertReady(): void
    {
        if (! config('tenant.enabled')) {
            throw new MarketRejected(503, 'UPSTREAM_UNAVAILABLE', 'tenant mode disabled for this service', ['service' => 'forms-service']);
        }
        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new MarketRejected(503, 'UPSTREAM_UNAVAILABLE', 'mongodb extension not installed or mongodb disabled', ['service' => 'forms-service']);
        }
    }

    /**
     * @template T
     *
     * @param  callable(string, string): T  $fn
     * @return T
     */
    private function withTenant(int $companyId, callable $fn): mixed
    {
        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        try {
            return $fn($conn, $this->connections->tenantMysqlDatabaseName($companyId));
        } finally {
            DB::purge($conn);
        }
    }

    /** 照上游 FormInstanceService::ensureMysqlIndexTable（私有方法）建索引表：新装的系统还没有过一条记录时这张表不存在 */
    private function ensureIndexTable(string $conn, string $table, int $appId): void
    {
        if (Schema::connection($conn)->hasTable($table)) {
            return;
        }
        $s = (string) $appId;
        Schema::connection($conn)->create($table, function (Blueprint $t) use ($s): void {
            $t->id();
            $t->unsignedBigInteger('definition_id');
            $t->string('mongo_instance_id', 24);
            $t->unsignedInteger('system_id');
            $t->unsignedInteger('column_id');
            $t->string('status', 32)->default('draft');
            $t->unsignedBigInteger('created_by');
            $t->timestamps();
            $t->index(['definition_id', 'created_at'], 'idx_fii_def_'.$s);
            $t->index(['system_id', 'column_id', 'created_at'], 'idx_fii_sys_'.$s);
            $t->index(['mongo_instance_id'], 'idx_fii_mongo_'.$s);
        });
    }
}
