<?php

namespace Jdy2\TenantKit\Tests\Market\Support;

use Jdy2\TenantKit\Adapters\Ports\DataFactoryPort;

/** 数据工厂的内存实现：数据源登记、数据流画布、发布后输出字段（字段 id 每个企业不同，按名回查） */
final class MemoryDataFactory implements DataFactoryPort
{
    /** @var array<string, array<string, mixed>> source_code => 数据源 */
    public array $sources = [];

    /** @var array<int, array<string, mixed>> */
    public array $flows = [];

    /** @var array<int, list<array{fieldId: string, fieldName: string}>> */
    public array $fields = [];

    public int $next = 30;

    public function __construct(private readonly string $fieldPrefix = 'f_') {}

    public function listDataSources(int $systemId): array
    {
        return array_values(array_filter($this->sources, static fn ($s) => str_starts_with((string) $s['source_code'], 'cube_'.$systemId.'_')));
    }

    public function registerDataset(int $systemId, int $columnId, string $datasetName, string $menuName, array $fieldCodes): string
    {
        $code = 'cube_'.$systemId.'_'.$columnId;
        $this->sources[$code] = ['source_code' => $code, 'dataset_name' => $datasetName, 'menu_name' => $menuName, 'fields' => array_map(static fn ($c) => ['field_code' => $c], $fieldCodes)];

        return $code;
    }

    public function deleteDataset(int $systemId, string $sourceCode): void
    {
        unset($this->sources[$sourceCode]);
    }

    public function listFlows(int $systemId): array
    {
        return array_values(array_map(static fn ($f) => ['id' => $f['id'], 'flow_name' => $f['flow_name']], array_filter($this->flows, static fn ($f) => $f['_sys'] === $systemId)));
    }

    public function getFlow(int $systemId, int $flowId): ?array
    {
        $f = $this->flows[$flowId] ?? null;
        if ($f === null) {
            return null;
        }
        unset($f['_sys']);

        return $f;
    }

    public function saveFlow(int $systemId, string $name, array $nodes, array $edges): int
    {
        $id = ++$this->next;
        $n = 0;
        $ids = [];
        foreach ($nodes as $i => $node) {
            $nodes[$i]['id'] = $id * 100 + (++$n);
            $ids[$node['client_id']] = $nodes[$i]['id'];
        }
        $e = array_map(static fn ($x) => ['from_node_id' => $ids[$x['from_client_id']], 'to_node_id' => $ids[$x['to_client_id']]], $edges);
        $this->flows[$id] = ['id' => $id, 'flow_name' => $name, 'nodes' => $nodes, 'edges' => $e, 'schedule' => ['is_enabled' => false], '_sys' => $systemId];

        return $id;
    }

    public function publishFlow(int $systemId, int $flowId): void
    {
        $this->fields[$flowId] = [['fieldId' => $this->fieldPrefix.$flowId.'_1', 'fieldName' => '等级'], ['fieldId' => $this->fieldPrefix.$flowId.'_2', 'fieldName' => '费用合计']];
    }

    public function scheduleFlow(int $systemId, int $flowId, array $schedule): void
    {
        $this->flows[$flowId]['schedule'] = $schedule;
    }

    public function deleteFlow(int $systemId, int $flowId): void
    {
        unset($this->flows[$flowId], $this->fields[$flowId]);
    }

    public function flowFields(int $systemId, int $flowId): array
    {
        return $this->fields[$flowId] ?? [];
    }

    public function flowTable(int $systemId, int $flowId): ?string
    {
        return 'df_rt_'.$systemId.'_'.$flowId;
    }
}
