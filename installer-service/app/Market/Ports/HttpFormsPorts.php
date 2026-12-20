<?php

namespace App\Market\Ports;

use App\Market\Support\ServiceHttp;
use Jdy2\TenantKit\Adapters\Ports\DemoDataPort;
use Jdy2\TenantKit\Adapters\Ports\MigrationPort;

/**
 * forms 9202 的市场口（E6 + 示例数据，MG.md §6）：/api/v1/internal/market/instances/*。
 *  - bulk-patch：migration_id 由 MI 补（PortContext::migrationId，Port 签名里没有）；idempotency_key 必填；返回 data.changed。
 *  - demo-seed：服务端缺省 status=submitted，kit 约定示例数据是草稿，这里**显式传 draft**；tag 必填（按安装实例登记，卸载可整批清）。
 */
final class HttpFormsPorts implements MigrationPort, DemoDataPort
{
    private const P = '/api/v1/internal/market/instances';

    /** 迁移每批的条数上限（forms 端 ≤500） */
    public const BATCH = 500;

    private int $batchNo = 0;

    public function __construct(private readonly PortContext $c, private readonly string $migrationSuffix = '') {}

    // ------------------------------------------------ MigrationPort

    public function listInstances(int $systemId, int $columnId, array|int $fieldIdsOrLimit = [], ?string $cursor = null, int $limit = 200): array
    {
        // 两个接口同名不同签名（参数用 array|int 联合类型，对两边都兼容）：DemoDataPort::listInstances($sys, $col, int $limit)；MigrationPort::listInstances($sys, $col, array $fieldIds, ?cursor, limit)
        if (is_int($fieldIdsOrLimit)) {
            $d = $this->send('/query', ['system_id' => $systemId, 'column_id' => $columnId, 'limit' => max(1, min(500, $fieldIdsOrLimit)), 'with_subforms' => true]);

            return array_map(static fn ($i) => ['root_values' => (array) ($i['root_values'] ?? []), 'subform_values' => (array) ($i['subform_values'] ?? [])], (array) ($d['items'] ?? []));
        }
        $body = ['system_id' => $systemId, 'column_id' => $columnId, 'field_ids' => array_values($fieldIdsOrLimit), 'key_by' => 'id', 'limit' => max(1, min(500, $limit))];
        if ($cursor !== null && $cursor !== '') {
            $body['cursor'] = $cursor;
        }
        $d = $this->send('/query', $body);

        return ['items' => array_map(static fn ($i) => ['id' => (string) $i['id'], 'values' => (array) ($i['values'] ?? [])], (array) ($d['items'] ?? [])), 'next' => isset($d['next']) && $d['next'] !== '' ? (string) $d['next'] : null];
    }

    public function bulkPatch(int $systemId, int $columnId, array $patches): int
    {
        $this->batchNo++;
        $mig = $this->c->migrationId($this->migrationSuffix);
        $d = $this->send('/bulk-patch', ['system_id' => $systemId, 'column_id' => $columnId, 'key_by' => 'id', 'patches' => array_values($patches),
            'migration_id' => $mig, 'idempotency_key' => substr($mig.':c'.$columnId.':b'.$this->batchNo.':'.substr(hash('sha256', json_encode($patches)), 0, 12), 0, 120)]);

        return (int) ($d['changed'] ?? 0);
    }

    // ------------------------------------------------ DemoDataPort

    public function createInstance(int $systemId, int $columnId, int $definitionId, array $rootValues, array $subformValues): string
    {
        $row = ['root_values' => $rootValues, 'subform_values' => $subformValues];
        $d = $this->send('/demo-seed', ['system_id' => $systemId, 'definition_id' => $definitionId, 'column_id' => $columnId, 'rows' => [$row],
            'tag' => $this->c->demoTag(), 'status' => 'draft', 'idempotency_key' => substr($this->c->idem('demo', $row), 0, 120)]);

        return (string) (((array) ($d['inserted'] ?? []))[0] ?? '');
    }

    public function deleteInstance(int $systemId, int $columnId, string $mongoInstanceId): void
    {
        $this->send('/demo-purge', ['instance_ids' => [$mongoInstanceId], 'system_id' => $systemId, 'column_id' => $columnId]);
    }

    /** 数据导出（data_export）：分页读整行 */
    public function page(int $systemId, int $columnId, ?string $cursor, int $limit = 200): array
    {
        $body = ['system_id' => $systemId, 'column_id' => $columnId, 'limit' => $limit, 'with_subforms' => true];
        if ($cursor !== null && $cursor !== '') {
            $body['cursor'] = $cursor;
        }

        return $this->send('/query', $body);
    }

    private function send(string $path, array $body): array
    {
        return ServiceHttp::send('forms', 'POST', ServiceHttp::url('forms', self::P.$path), ServiceHttp::marketHeaders('forms', $this->c->companyId, $this->c->userId), $body);
    }
}
