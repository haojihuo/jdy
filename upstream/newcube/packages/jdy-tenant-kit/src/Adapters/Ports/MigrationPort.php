<?php

namespace Jdy2\TenantKit\Adapters\Ports;

/**
 * 数据迁移（二批，E6）：forms `POST internal/market/instances/bulk-patch`（MG 交付，绕过只读和流程锁），MI 实现本接口。
 * 值按字段 id（fld_x）读写，root_values 层。
 */
interface MigrationPort
{
    /**
     * 分页读实例（只读需要的字段）。
     *
     * @param  list<string>  $fieldIds
     * @return array{items: list<array{id: string, values: array<string, mixed>}>, next: ?string}
     */
    public function listInstances(int $systemId, int $columnId, array $fieldIds, ?string $cursor, int $limit): array;

    /**
     * 批量改值；返回实际改了的条数。
     *
     * @param  list<array{id: string, values: array<string, mixed>}>  $patches
     */
    public function bulkPatch(int $systemId, int $columnId, array $patches): int;
}
