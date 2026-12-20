<?php

namespace App\Jdy2\CustomerStats;

use App\Infrastructure\Mongo\MongoBsonJson;
use App\Services\Tenant\TenantConnectionManager;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Command;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;
use Throwable;

/**
 * jdy2 overlay 新增文件（W3 客户统计）：forms 的 Mongo 只读助手。
 *
 *  - dbBytes：租户 Mongo 库（与 MySQL 租户库同名）dbStats 的 dataSize + indexSize；连不上返回 null。
 *    同一请求里第一次连不上就记住，后面的企业直接 null，不再一家家等超时。
 *  - schemaDocument：按 ObjectId 读一条表单 schema 文档（只读）。
 * 连接用上游 TenantConnectionManager::buildMongoDsn（同账号），另加短超时，单次不拖过客户中心 2 秒预算。
 */
class FormsMongoStats
{
    private ?Manager $manager = null;

    private bool $down = false;

    public function __construct(private readonly TenantConnectionManager $connections) {}

    public function enabled(): bool
    {
        return (bool) config('tenant.mongodb_enabled', true) && class_exists(Manager::class);
    }

    private function manager(): Manager
    {
        return $this->manager ??= new Manager($this->connections->buildMongoDsn(), [
            'connectTimeoutMS' => 500,
            'serverSelectionTimeoutMS' => 800,
            'socketTimeoutMS' => 1500,
        ]);
    }

    public function dbBytes(string $database): ?int
    {
        if ($this->down || ! $this->enabled()) {
            return null;
        }
        try {
            $cursor = $this->manager()->executeCommand($database, new Command(['dbStats' => 1, 'scale' => 1]));
            $row = MongoBsonJson::normalize((array) ($cursor->toArray()[0] ?? []));

            return (int) (($row['dataSize'] ?? 0) + ($row['indexSize'] ?? 0));
        } catch (Throwable $e) {
            $this->down = true;
            report($e);

            return null;
        }
    }

    /** @return array<string, mixed>|null */
    public function schemaDocument(string $database, string $collection, string $objectIdHex): ?array
    {
        if (! $this->enabled() || ! preg_match('/^[a-f0-9]{24}$/i', $objectIdHex) || ! preg_match('/^[A-Za-z0-9_]{1,64}$/', $collection)) {
            return null;
        }
        $cursor = $this->manager()->executeQuery($database.'.'.$collection, new Query(['_id' => new ObjectId($objectIdHex)], ['limit' => 1, 'projection' => ['schema' => 1, 'title' => 1]]));
        $rows = $cursor->toArray();

        return $rows === [] ? null : MongoBsonJson::normalize((array) $rows[0]);
    }
}
