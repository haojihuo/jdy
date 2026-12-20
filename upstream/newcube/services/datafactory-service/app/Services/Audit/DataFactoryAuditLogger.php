<?php

namespace App\Services\Audit;

use App\Models\DfDataFactoryAuditLog;
use App\Services\Mongo\DataFactoryMongoClient;
use Illuminate\Support\Str;

/**
 * 数据工厂敏感操作审计：同时写入 MySQL + MongoDB（双写过渡期）。
 *
 * 待 MongoDB 稳定运行后可移除 MySQL 写入，仅保留 MongoDB。
 */
final class DataFactoryAuditLogger
{
    public function __construct(
        private readonly DataFactoryMongoClient $mongo,
    ) {}

    public function log(
        int $appId,
        string $action,
        string $entityType,
        int $entityId,
        ?int $tenantId = null,
        ?int $operatorId = null,
        ?string $requestIp = null,
        ?array $detail = null,
    ): void {
        DfDataFactoryAuditLog::query()->create([
            'tenant_id' => $tenantId,
            'app_id' => $appId,
            'action' => Str::limit($action, 64, ''),
            'entity_type' => Str::limit($entityType, 32, ''),
            'entity_id' => $entityId,
            'operator_id' => $operatorId,
            'request_ip' => $requestIp !== null && $requestIp !== '' ? Str::limit($requestIp, 45, '') : null,
            'detail_json' => $detail,
            'created_at' => now(),
        ]);

        try {
            $this->mongo->insertOne('df_audit_logs', [
                'app_id' => $appId,
                'action' => Str::limit($action, 64, ''),
                'entity_type' => Str::limit($entityType, 32, ''),
                'entity_id' => $entityId,
                'tenant_id' => $tenantId,
                'operator_id' => $operatorId,
                'request_ip' => $requestIp !== null && $requestIp !== '' ? Str::limit($requestIp, 45, '') : null,
                'detail' => $detail,
                'created_at' => new \MongoDB\BSON\UTCDateTime((int) (time() * 1000)),
            ]);
        } catch (\Throwable) {
            // MongoDB write failure is non-critical during dual-write phase
        }
    }
}
