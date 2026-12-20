<?php

namespace App\Infrastructure\Mongo;

use App\Services\Tenant\TenantConnectionManager;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

/**
 * 租户 Mongo 写入封装：按库名（与 MySQL 租户库同名）操作集合。
 *
 * 本服务仅保留打印模板所需的读写方法。
 */
class TenantMongoWriter implements TenantMongoStore
{
    /** @var array<string, Manager> DSN → 复用 Manager，避免本地每次 new 握手拖慢详情 */
    private static array $managersByDsn = [];

    public function __construct(
        private readonly TenantConnectionManager $connections
    ) {}

    private function manager(): Manager
    {
        if (! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed');
        }

        $dsn = $this->connections->buildMongoDsn();
        if (! isset(self::$managersByDsn[$dsn])) {
            self::$managersByDsn[$dsn] = new Manager($dsn);
        }

        return self::$managersByDsn[$dsn];
    }

    /**
     * 插入任意集合文档，返回 24 位十六进制 _id 字符串。
     *
     * @param  array<string, mixed>  $document
     */
    public function insertDocument(string $databaseName, string $collection, array $document): string
    {
        $oid = new ObjectId;
        $document['_id'] = $oid;
        $now = new UTCDateTime;

        if (! isset($document['created_at'])) {
            $document['created_at'] = $now;
        }
        if (! isset($document['updated_at'])) {
            $document['updated_at'] = $now;
        }

        $manager = $this->manager();
        $namespace = $databaseName.'.'.$collection;
        $bulk = new BulkWrite;
        $bulk->insert($document);

        $manager->executeBulkWrite($namespace, $bulk);

        return (string) $oid;
    }

    /**
     * 按 _id 删除文档（用于 MySQL 写入失败时的补偿）。
     * 集合名必须显式传入，避免应用隔离开启时误删旧集合 print_templates。
     */
    public function deleteById(string $databaseName, string $objectIdHex, string $collection): void
    {
        $manager = $this->manager();
        $namespace = $databaseName.'.'.$collection;
        $bulk = new BulkWrite;
        $bulk->delete(['_id' => new ObjectId($objectIdHex)], ['limit' => 1]);
        $manager->executeBulkWrite($namespace, $bulk);
    }

    /**
     * 按 _id 局部更新文档（$set）。
     *
     * @param  array<string, mixed>  $setFields
     */
    public function updateById(string $databaseName, string $collection, string $objectIdHex, array $setFields): void
    {
        $setFields['updated_at'] = new UTCDateTime;

        $manager = $this->manager();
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
     * 按 _id 整文档替换（用于更新失败后的完整快照恢复，避免 $set 残留新增字段）。
     *
     * @param  array<string, mixed>  $document
     */
    public function replaceById(string $databaseName, string $collection, string $objectIdHex, array $document): void
    {
        unset($document['_id']);
        // 快照整文档替换：保留 snapshot 内原有 updated_at，不得改写

        $manager = $this->manager();
        $namespace = $databaseName.'.'.$collection;
        $bulk = new BulkWrite;
        // 非 $ 操作符文档 = 整文档替换
        $bulk->update(
            ['_id' => new ObjectId($objectIdHex)],
            $document,
            ['multi' => false]
        );
        $result = $manager->executeBulkWrite($namespace, $bulk);
        if ($result->getMatchedCount() < 1) {
            throw new \RuntimeException('document not found');
        }
    }

    /**
     * 按 ObjectId 读取单条文档（只读，BSON 归一化为可 JSON 结构）。
     *
     * @return array<string, mixed>|null
     */
    public function findOneById(string $databaseName, string $collection, string $objectIdHex): ?array
    {
        $row = $this->findOneRawById($databaseName, $collection, $objectIdHex);
        if ($row === null) {
            return null;
        }

        return MongoBsonJson::normalize($row);
    }

    /**
     * 按 ObjectId 读取原始文档（保留 BSON 类型），供补偿快照整文档替换使用。
     *
     * @return array<string, mixed>|null
     */
    public function findOneRawById(string $databaseName, string $collection, string $objectIdHex): ?array
    {
        $manager = $this->manager();
        $namespace = $databaseName.'.'.$collection;
        $cursor = $manager->executeQuery($namespace, new Query(['_id' => new ObjectId($objectIdHex)], ['limit' => 1]));
        $rows = $cursor->toArray();
        if (count($rows) === 0) {
            return null;
        }

        return (array) $rows[0];
    }
}
