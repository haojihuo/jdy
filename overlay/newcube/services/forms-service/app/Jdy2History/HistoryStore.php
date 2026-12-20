<?php

namespace App\Jdy2History;

use App\Infrastructure\Mongo\MongoBsonJson;
use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\TenantConnectionManager;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;

/**
 * jdy2 overlay 新增文件（第四波 Z3）：修改历史存在租户 Mongo（库名 = 租户库名）的 jdy2_instance_history 集合。
 *
 * 一条文档：{system_id, column_id, instance_id, definition_id, op, source, actor_user_id, actor_name, at,
 *           request_id, changes[], subform_summary[], status_change?, changed_codes[], instance_created_by, expire_at?}
 * 索引：instance_id + at、system_id + column_id + at；保留天数 > 0 时 expire_at 上的 TTL 索引（到期即删）。
 * 索引每个进程每个库建一次（createIndexes 对已存在的同名同结构索引是空操作）。
 */
class HistoryStore
{
    public const COLLECTION = 'jdy2_instance_history';

    /** @var array<string, true> */
    private static array $indexed = [];

    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly TenantMongoWriter $mongo,
    ) {}

    public function databaseName(int $companyId): string
    {
        return $this->connections->tenantMysqlDatabaseName($companyId);
    }

    /** @param array<string, mixed> $doc */
    public function insert(int $companyId, array $doc): void
    {
        $db = $this->databaseName($companyId);
        $this->ensureIndexes($db);
        $retention = (int) config('jdy2_form_history.retention_days', 0);
        $now = new UTCDateTime;
        $doc['at'] = $now;
        if ($retention > 0) {
            $doc['expire_at'] = new UTCDateTime(((int) (string) $now) + $retention * 86400 * 1000);
        }
        $doc['created_at'] = $now;
        $doc['updated_at'] = $now;
        $manager = new Manager($this->connections->buildMongoDsn());
        $bulk = new BulkWrite;
        $bulk->insert($doc);
        $manager->executeBulkWrite($db.'.'.self::COLLECTION, $bulk);
    }

    /**
     * @param  array<string, mixed>  $filter
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function page(int $companyId, array $filter, int $page, int $perPage): array
    {
        $db = $this->databaseName($companyId);
        $total = $this->mongo->countDocuments($db, self::COLLECTION, $filter);
        if ($total === 0) {
            return ['items' => [], 'total' => 0];
        }
        $manager = new Manager($this->connections->buildMongoDsn());
        $cursor = $manager->executeQuery($db.'.'.self::COLLECTION, new Query($filter, [
            'sort' => ['at' => -1, '_id' => -1],
            'skip' => max(0, ($page - 1) * $perPage),
            'limit' => $perPage,
            'projection' => ['expire_at' => 0, 'created_at' => 0, 'updated_at' => 0],
        ]));
        $items = [];
        foreach ($cursor as $doc) {
            $row = MongoBsonJson::normalize((array) $doc);
            $row['id'] = (string) ($row['_id'] ?? '');
            unset($row['_id']);
            $items[] = $row;
        }

        return ['items' => $items, 'total' => $total];
    }

    private function ensureIndexes(string $db): void
    {
        $retention = (int) config('jdy2_form_history.retention_days', 0);
        $key = $db.'|'.($retention > 0 ? 'ttl' : 'plain');
        if (isset(self::$indexed[$key])) {
            return;
        }
        $indexes = [
            ['key' => ['instance_id' => 1, 'at' => -1], 'name' => 'jdy2_hist_instance_at'],
            ['key' => ['system_id' => 1, 'column_id' => 1, 'at' => -1], 'name' => 'jdy2_hist_column_at'],
        ];
        if ($retention > 0) {
            $indexes[] = ['key' => ['expire_at' => 1], 'name' => 'jdy2_hist_ttl', 'expireAfterSeconds' => 0];
        }
        // 索引建不上（权限、并发同时建）不影响写入：记一次日志，下个进程再试
        try {
            $this->mongo->createIndexes($db, self::COLLECTION, $indexes);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('jdy2.form_history.index_failed', ['db' => $db, 'error' => $e->getMessage()]);
        }
        self::$indexed[$key] = true;
    }

    /** 测试用：删掉某企业的全部历史（只在测试里调） */
    public function dropForTests(int $companyId): void
    {
        $manager = new Manager($this->connections->buildMongoDsn());
        try {
            $manager->executeCommand($this->databaseName($companyId), new Command(['drop' => self::COLLECTION]));
        } catch (\Throwable) {
        }
        self::$indexed = [];
    }
}
