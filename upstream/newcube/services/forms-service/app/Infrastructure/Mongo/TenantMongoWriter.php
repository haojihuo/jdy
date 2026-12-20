<?php

namespace App\Infrastructure\Mongo;

use App\Services\Tenant\TenantConnectionManager;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\Exception\Exception;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

/**
 * 租户 Mongo 写入封装：按库名（与 MySQL 租户库同名）操作集合。
 */
class TenantMongoWriter
{
    public function __construct(
        private readonly TenantConnectionManager $connections
    ) {}

    /**
     * 插入任意集合文档，返回 24 位十六进制 _id 字符串。
     *
     * @param  array<string, mixed>  $document
     */
    public function insertDocument(string $databaseName, string $collection, array $document): string
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        // jdy2-audit: Z-088 caller-supplied id —— 调用方可以事先定好 _id（先占 MySQL 索引行再写 Mongo 时要用）
        $oid = ($document['_id'] ?? null) instanceof ObjectId ? $document['_id'] : new ObjectId;
        $document['_id'] = $oid;
        $now = new UTCDateTime;

        if (! isset($document['created_at'])) {
            $document['created_at'] = $now;
        }
        if (! isset($document['updated_at'])) {
            $document['updated_at'] = $now;
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $namespace = $databaseName.'.'.$collection;
        $bulk = new BulkWrite;
        $bulk->insert($document);

        $manager->executeBulkWrite($namespace, $bulk);

        return (string) $oid;
    }

    /**
     * 插入一条设计器 Schema 文档，返回 24 位十六进制 _id 字符串。
     *
     * @param  array<string, mixed>  $document  根级字段（须含 schema 等）
     * @param  string  $collection  目标集合名（方案 B1 隔离模式下传 system_{appId}_form_schemas）
     */
    public function insertSchemaDocument(string $databaseName, array $document, string $collection = 'form_designer_schemas'): string
    {
        return $this->insertDocument($databaseName, $collection, $document);
    }

    /**
     * 按 _id 删除文档（用于 MySQL 写入失败时的补偿）。
     */
    public function deleteById(string $databaseName, string $objectIdHex, string $collection = 'form_designer_schemas'): void
    {
        if (! class_exists(Manager::class)) {
            return;
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $namespace = $databaseName.'.'.$collection;
        $bulk = new BulkWrite;
        $bulk->delete(['_id' => new ObjectId($objectIdHex)], ['limit' => 1]);
        $manager->executeBulkWrite($namespace, $bulk);
    }

    /**
     * 按条件批量删除文档（limit=0 表示删除全部匹配项）。
     *
     * @param  array<string, mixed>  $filter
     */
    public function deleteManyByFilter(string $databaseName, string $collection, array $filter): void
    {
        if (! class_exists(Manager::class)) {
            return;
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $namespace = $databaseName.'.'.$collection;
        $bulk = new BulkWrite;
        $bulk->delete($filter, ['limit' => 0]);
        $manager->executeBulkWrite($namespace, $bulk);
    }

    /**
     * 按 _id 局部更新文档（$set）。
     *
     * @param  array<string, mixed>  $setFields
     */
    public function updateById(string $databaseName, string $collection, string $objectIdHex, array $setFields): void
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $setFields['updated_at'] = new UTCDateTime;

        $manager = new Manager($this->connections->buildMongoDsn());
        $namespace = $databaseName.'.'.$collection;
        $bulk = new BulkWrite;
        $bulk->update(
            ['_id' => new ObjectId($objectIdHex)],
            ['$set' => $setFields],
            ['multi' => false]
        );
        $result = $manager->executeBulkWrite($namespace, $bulk);
        if ($result->getMatchedCount() < 1) {
            throw new \RuntimeException('document not found');
        }
    }

    /**
     * 按 ObjectId 读取单条文档（只读）。
     *
     * @return array<string, mixed>|null
     */
    public function findOneById(string $databaseName, string $collection, string $objectIdHex): ?array
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $namespace = $databaseName.'.'.$collection;
        $cursor = $manager->executeQuery($namespace, new Query(['_id' => new ObjectId($objectIdHex)], ['limit' => 1]));
        $rows = $cursor->toArray();
        if (count($rows) === 0) {
            return null;
        }

        return MongoBsonJson::normalize((array) $rows[0]);
    }

    /**
     * 按 _id $in 批量查询。
     *
     * @param  array<int, string>  $objectIdHexList  24 位 hex 字符串列表
     * @return array<string, array<string, mixed>> key 为 mongo_object_id（hex）
     */
    public function findManyByIds(string $databaseName, string $collection, array $objectIdHexList): array
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $objectIdHexList = array_values(array_filter($objectIdHexList, static fn ($id) => is_string($id) && strlen($id) === 24));
        if ($objectIdHexList === []) {
            return [];
        }

        $oids = [];
        foreach ($objectIdHexList as $hex) {
            $oids[] = new ObjectId($hex);
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $namespace = $databaseName.'.'.$collection;
        $cursor = $manager->executeQuery($namespace, new Query(['_id' => ['$in' => $oids]]));

        $map = [];
        foreach ($cursor as $doc) {
            $row = MongoBsonJson::normalize((array) $doc);
            $id = $row['_id'] ?? null;
            if (is_string($id)) {
                $map[$id] = $row;
            }
        }

        return $map;
    }

    /**
     * 满足条件的文档条数。
     *
     * @param  array<string, mixed>  $filter
     */
    public function countDocuments(string $databaseName, string $collection, array $filter): int
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $cmd = new Command([
            'count' => $collection,
            'query' => $filter,
        ]);
        $cursor = $manager->executeCommand($databaseName, $cmd);
        $first = $cursor->toArray()[0] ?? null;
        if ($first === null) {
            return 0;
        }
        $arr = MongoBsonJson::normalize((array) $first);

        return (int) ($arr['n'] ?? 0);
    }

    /**
     * 分页查询（排序 + skip + limit）。
     *
     * @param  array<string, mixed>  $filter
     * @param  array<string, int>  $sort  如 ['line_no' => 1]
     * @return array<int, array<string, mixed>>
     */
    public function findPaged(string $databaseName, string $collection, array $filter, array $sort, int $skip, int $limit): array
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $namespace = $databaseName.'.'.$collection;
        $options = [
            'sort' => $sort,
            'skip' => max(0, $skip),
            'limit' => max(0, $limit),
        ];
        $cursor = $manager->executeQuery($namespace, new Query($filter, $options));
        $rows = [];
        foreach ($cursor as $doc) {
            $rows[] = MongoBsonJson::normalize((array) $doc);
        }

        return $rows;
    }

    /**
     * 按条件排序读取至多 maxLimit 条（用于实例详情聚合子表行等）。
     *
     * @param  array<string, mixed>  $filter
     * @param  array<string, int>  $sort
     * @return array<int, array<string, mixed>>
     */
    public function findLimitedSorted(
        string $databaseName,
        string $collection,
        array $filter,
        array $sort,
        int $maxLimit
    ): array {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $maxLimit = max(0, min(50000, $maxLimit));

        $manager = new Manager($this->connections->buildMongoDsn());
        $namespace = $databaseName.'.'.$collection;
        $options = [
            'sort' => $sort,
            'skip' => 0,
            'limit' => $maxLimit,
        ];
        $cursor = $manager->executeQuery($namespace, new Query($filter, $options));
        $rows = [];
        foreach ($cursor as $doc) {
            $rows[] = MongoBsonJson::normalize((array) $doc);
        }

        return $rows;
    }

    /**
     * 集合是否存在（用于迁移/复制前的存在性判断）。
     */
    public function collectionExists(string $databaseName, string $collection): bool
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $cmd = new Command([
            'listCollections' => 1,
            'filter' => ['name' => $collection],
            'nameOnly' => true,
        ]);
        $cursor = $manager->executeCommand($databaseName, $cmd);

        return count($cursor->toArray()) > 0;
    }

    /**
     * 运行一个以 $merge / $out 收尾的写聚合（无返回文档），用于把数据按条件复制到目标集合。
     *
     * @param  array<int, array<string, mixed>>  $pipeline
     */
    public function runWriteAggregate(string $databaseName, string $sourceCollection, array $pipeline): void
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $cmd = new Command([
            'aggregate' => $sourceCollection,
            'pipeline' => $pipeline,
            'cursor' => new \stdClass,
        ]);
        // $merge/$out 不返回业务文档；执行即完成写入。
        $manager->executeCommand($databaseName, $cmd);
    }

    /**
     * aggregate pipeline，返回文档数组（已做 BSON 归一化）。
     *
     * allowDiskUse：按表单字段排序/分组只能走内存（字段路径 root_values.{fieldId} 动态，
     * 无法预建索引），超过 100MB 时 Mongo 默认直接报错；允许落盘换成变慢而不是查询失败。
     *
     * @param  array<int, array<string, mixed>>  $pipeline
     * @return array<int, array<string, mixed>>
     */
    public function aggregate(string $databaseName, string $collection, array $pipeline): array
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $cmd = new Command([
            'aggregate' => $collection,
            'pipeline' => $pipeline,
            'allowDiskUse' => true,
            'cursor' => new \stdClass,
        ]);
        $cursor = $manager->executeCommand($databaseName, $cmd);

        $out = [];
        foreach ($cursor as $doc) {
            $out[] = MongoBsonJson::normalize((array) $doc);
        }

        return $out;
    }

    /**
     * 创建索引（幂等）：同名同规格的索引已存在时 Mongo 直接忽略，可重复执行。
     *
     * 注意集合不存在时本命令会顺带建出空集合，调用方需先用 {@see collectionExists} 判断。
     *
     * @param  list<array{key: array<string, int>, name: string}>  $indexes
     */
    public function createIndexes(string $databaseName, string $collection, array $indexes): void
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }
        if ($indexes === []) {
            return;
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $cmd = new Command([
            'createIndexes' => $collection,
            'indexes' => $indexes,
        ]);
        $manager->executeCommand($databaseName, $cmd);
    }

    /**
     * 库内集合名列表（用于按命名规则发现目标集合，避免依赖 MySQL 侧的旧定义表）。
     *
     * @return list<string>
     */
    public function listCollectionNames(string $databaseName): array
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        $cmd = new Command([
            'listCollections' => 1,
            'nameOnly' => true,
        ]);
        $cursor = $manager->executeCommand($databaseName, $cmd);

        $names = [];
        foreach ($cursor as $doc) {
            $row = MongoBsonJson::normalize((array) $doc);
            if (isset($row['name']) && is_string($row['name'])) {
                $names[] = $row['name'];
            }
        }

        return $names;
    }

    /**
     * 已有索引名列表；集合不存在时返回空数组。
     *
     * @return list<string>
     */
    public function listIndexNames(string $databaseName, string $collection): array
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $manager = new Manager($this->connections->buildMongoDsn());
        try {
            $cursor = $manager->executeCommand($databaseName, new Command(['listIndexes' => $collection]));
        } catch (Exception) {
            // NamespaceNotFound：集合还没建出来，视为无索引
            return [];
        }

        $names = [];
        foreach ($cursor as $doc) {
            $row = MongoBsonJson::normalize((array) $doc);
            if (isset($row['name']) && is_string($row['name'])) {
                $names[] = $row['name'];
            }
        }

        return $names;
    }
}
