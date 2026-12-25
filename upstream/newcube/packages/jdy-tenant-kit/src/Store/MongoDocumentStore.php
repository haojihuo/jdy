<?php

namespace Jdy2\TenantKit\Store;

use MongoDB\BSON\ObjectId;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

/**
 * ext-mongodb 原生驱动实现（不依赖 mongodb/mongodb 库，部署时少一个 composer 依赖）。
 * BSON 转 PHP 数组用 typeMap=array；日期、ObjectId 等转成字符串，保证哈希可比。
 */
final class MongoDocumentStore implements DocumentStore
{
    public function __construct(private readonly Manager $manager, private readonly string $database) {}

    public static function connect(string $uri, string $database): self
    {
        return new self(new Manager($uri), $database);
    }

    public function findByIds(string $collection, array $ids): array
    {
        $out = [];
        foreach ($this->findRawByIds($collection, $ids) as $id => $doc) {
            $out[$id] = self::plain($doc);
        }

        return $out;
    }

    /**
     * 保留 BSON 类型（ObjectId、UTCDateTime）的读法：克隆用，写进沙箱后与生产文档逐字节同类型，
     * 上游服务按日期类型读 created_at 不会出错。
     *
     * @return array<string, array<string, mixed>>
     */
    public function findRawByIds(string $collection, array $ids): array
    {
        $oids = [];
        foreach ($ids as $id) {
            if (is_string($id) && preg_match('/^[0-9a-f]{24}$/i', $id)) {
                $oids[] = new ObjectId($id);
            }
        }
        if ($oids === []) {
            return [];
        }
        $cursor = $this->manager->executeQuery($this->database.'.'.$collection, new Query(['_id' => ['$in' => $oids]]));
        $cursor->setTypeMap(['root' => 'array', 'document' => 'array', 'array' => 'array']);
        $out = [];
        foreach ($cursor as $doc) {
            $out[(string) $doc['_id']] = $doc;
        }

        return $out;
    }

    public function insertMany(string $collection, array $docs): void
    {
        if ($docs === []) {
            return;
        }
        $bulk = new BulkWrite(['ordered' => true]);
        foreach ($docs as $doc) {
            // 按 _id upsert 整份替换：克隆任务失败重试时不会因重复键中断
            $id = $doc['_id'] instanceof ObjectId ? $doc['_id'] : new ObjectId((string) $doc['_id']);
            unset($doc['_id']);
            $bulk->update(['_id' => $id], $doc, ['upsert' => true]);
        }
        $this->manager->executeBulkWrite($this->database.'.'.$collection, $bulk);
    }

    public function insertOne(string $collection, array $doc): string
    {
        $id = isset($doc['_id']) ? new ObjectId((string) $doc['_id']) : new ObjectId();
        $doc['_id'] = $id;
        $bulk = new BulkWrite();
        $bulk->insert($doc);
        $this->manager->executeBulkWrite($this->database.'.'.$collection, $bulk);

        return (string) $id;
    }

    public function replaceOne(string $collection, string $id, array $doc): void
    {
        unset($doc['_id']);
        $bulk = new BulkWrite();
        $bulk->update(['_id' => new ObjectId($id)], $doc, ['upsert' => false]);
        $this->manager->executeBulkWrite($this->database.'.'.$collection, $bulk);
    }

    public function deleteByIds(string $collection, array $ids): void
    {
        $bulk = new BulkWrite();
        foreach ($ids as $id) {
            $bulk->delete(['_id' => new ObjectId((string) $id)]);
        }
        if ($bulk->count() > 0) {
            $this->manager->executeBulkWrite($this->database.'.'.$collection, $bulk);
        }
    }

    /** BSON 对象 → 标量（ObjectId → 十六进制串，UTCDateTime → ISO 串） */
    private static function plain(mixed $v): mixed
    {
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::plain($x);
            }

            return $v;
        }
        if ($v instanceof ObjectId) {
            return (string) $v;
        }
        if ($v instanceof \MongoDB\BSON\UTCDateTime) {
            return $v->toDateTime()->format(DATE_ATOM);
        }
        if (is_object($v)) {
            return self::plain((array) $v);
        }

        return $v;
    }
}
