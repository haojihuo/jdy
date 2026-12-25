<?php

namespace App\Jdy2SystemTrash\Purge;

use Generator;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

/** 清理要用到的几个 Mongo 读写。连接参数沿用服务自己的 tenant.mongodb 配置。 */
final class Docs
{
    private ?Manager $manager = null;

    /** @var array<string, array<string, true>> */
    private array $names = [];

    public function has(string $db, string $collection): bool
    {
        return isset($this->collections($db)[$collection]);
    }

    /** @return array<string, true> */
    public function collections(string $db): array
    {
        if (! isset($this->names[$db])) {
            $this->names[$db] = [];
            foreach ($this->manager()->executeCommand($db, new Command(['listCollections' => 1, 'nameOnly' => true])) as $c) {
                $this->names[$db][(string) $c->name] = true;
            }
        }

        return $this->names[$db];
    }

    /** @param array<string, mixed> $filter */
    public function count(string $db, string $collection, array $filter): int
    {
        if (! $this->has($db, $collection)) {
            return 0;
        }
        $rows = $this->manager()->executeCommand($db, new Command(['aggregate' => $collection, 'pipeline' => [['$match' => $filter === [] ? new \stdClass : $filter], ['$count' => 'n']], 'cursor' => new \stdClass]))->toArray();

        return (int) ($rows[0]->n ?? 0);
    }

    /** @param array<string, mixed> $filter @return list<ObjectId> */
    public function ids(string $db, string $collection, array $filter, int $limit = 0): array
    {
        if (! $this->has($db, $collection)) {
            return [];
        }
        $out = [];
        foreach ($this->manager()->executeQuery("$db.$collection", new Query($filter, ['projection' => ['_id' => 1]] + ($limit > 0 ? ['limit' => $limit] : []))) as $d) {
            $out[] = $d->_id;
        }

        return $out;
    }

    /** 某一列有哪些值、各多少条 @param array<string, mixed> $filter @return Generator<int, array{0: mixed, 1: int}> */
    public function groups(string $db, string $collection, string $field, array $filter): Generator
    {
        if (! $this->has($db, $collection)) {
            return;
        }
        foreach ($this->manager()->executeCommand($db, new Command(['aggregate' => $collection, 'pipeline' => [['$match' => $filter], ['$group' => ['_id' => '$'.$field, 'n' => ['$sum' => 1]]]], 'cursor' => new \stdClass, 'allowDiskUse' => true])) as $r) {
            yield [$r->_id ?? null, (int) $r->n];
        }
    }

    /** @param array<string, mixed> $filter */
    public function delete(string $db, string $collection, array $filter): int
    {
        if ($filter === []) {
            throw new PurgeStop('不带条件的删除不做');
        }
        if (! $this->has($db, $collection)) {
            return 0;
        }
        $bulk = new BulkWrite;
        $bulk->delete($filter, ['limit' => 0]);

        return (int) $this->manager()->executeBulkWrite("$db.$collection", $bulk)->getDeletedCount();
    }

    /** 整份文档的原始字节，用来找附件地址 @param array<string, mixed> $filter @return Generator<int, string> */
    public function raw(string $db, string $collection, array $filter): Generator
    {
        $cursor = $this->manager()->executeQuery("$db.$collection", new Query($filter));
        $cursor->setTypeMap(['root' => 'bson']);
        foreach ($cursor as $d) {
            yield (string) $d;
        }
    }

    private function manager(): Manager
    {
        if ($this->manager === null) {
            $c = (array) config('tenant.mongodb', []);
            $options = (string) ($c['username'] ?? '') !== '' && (string) ($c['password'] ?? '') !== ''
                ? ['username' => (string) $c['username'], 'password' => (string) $c['password'], 'authSource' => (string) ($c['auth_db'] ?? 'admin')] : [];
            $this->manager = new Manager('mongodb://'.($c['host'] ?? '127.0.0.1').':'.(int) ($c['port'] ?? 27017).'/', $options + ['serverSelectionTimeoutMS' => 5000]);
        }

        return $this->manager;
    }
}
