<?php

namespace Jdy2\TenantKit\Tests\Market\Support;

use Jdy2\TenantKit\Adapters\Ports\MigrationPort;

final class MemoryMigrationPort implements MigrationPort
{
    /** @var array<string, array<string, mixed>> 实例 id => 值（按字段 id） */
    public array $rows = [];

    public int $calls = 0;

    public function listInstances(int $systemId, int $columnId, array $fieldIds, ?string $cursor, int $limit): array
    {
        $ids = array_keys($this->rows);
        $start = $cursor === null ? 0 : (int) $cursor;
        $items = [];
        foreach (array_slice($ids, $start, $limit) as $id) {
            $items[] = ['id' => (string) $id, 'values' => array_intersect_key($this->rows[$id], array_flip($fieldIds))];
        }

        return ['items' => $items, 'next' => $start + $limit < count($ids) ? (string) ($start + $limit) : null];
    }

    public function bulkPatch(int $systemId, int $columnId, array $patches): int
    {
        $this->calls++;
        foreach ($patches as $p) {
            $this->rows[$p['id']] = $p['values'] + $this->rows[$p['id']];
        }

        return count($patches);
    }
}
