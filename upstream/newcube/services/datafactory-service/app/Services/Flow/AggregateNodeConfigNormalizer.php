<?php

namespace App\Services\Flow;

/**
 * 聚合节点配置：统一 camelCase（前端）与 snake_case（库表 JSON）的读写形状。
 */
final class AggregateNodeConfigNormalizer
{
    /**
     * @param  array<string, mixed>  $config  来自 node.config_json 或 DB JSON 片段
     * @return array{groups: list<array{field_code: string, field_name: string, field_type: string, sort_order: int, group_mode: ?string, origin_node_id: ?string, origin_field_code: ?string}>, metrics: list<array{field_code: string, field_name: string, field_type: string, aggregate_func: string, alias_code: string, alias_name: string, sort_order: int, origin_node_id: ?string, origin_field_code: ?string}>}
     */
    public function normalize(array $config): array
    {
        $groups = [];
        $rawG = $config['groupFields'] ?? $config['group_fields'] ?? [];
        if (is_array($rawG)) {
            foreach ($rawG as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $fc = trim((string) ($row['fieldCode'] ?? $row['field_code'] ?? ''));
                $fn = trim((string) ($row['fieldName'] ?? $row['field_name'] ?? ''));
                $ft = strtolower(trim((string) ($row['fieldType'] ?? $row['field_type'] ?? 'string')));
                if ($fc === '' && $fn === '') {
                    continue;
                }
                if ($fn === '') {
                    $fn = $fc;
                }
                if ($fc === '') {
                    $fc = $fn;
                }
                if ($ft === '') {
                    $ft = 'string';
                }
                $onid = trim((string) ($row['originNodeId'] ?? $row['origin_node_id'] ?? ''));
                $ofc = trim((string) ($row['originFieldCode'] ?? $row['origin_field_code'] ?? ''));
                $groupMode = AggregateDateGroupMode::normalizeMode(
                    $row['selectedGroupMode'] ?? $row['group_mode'] ?? $row['groupMode'] ?? null,
                    $ft,
                );
                $groups[] = [
                    'field_code' => $fc,
                    'field_name' => $fn,
                    'field_type' => $ft,
                    'sort_order' => (int) ($row['sortOrder'] ?? $row['sort_order'] ?? $i),
                    'group_mode' => $groupMode,
                    'origin_node_id' => $onid !== '' ? $onid : null,
                    'origin_field_code' => $ofc !== '' ? $ofc : null,
                ];
            }
        }
        usort($groups, fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);

        $metrics = [];
        $rawM = $config['metrics'] ?? $config['aggregate_fields'] ?? [];
        if (is_array($rawM)) {
            foreach ($rawM as $i => $row) {
                if (! is_array($row)) {
                    continue;
                }
                $fc = trim((string) ($row['fieldCode'] ?? $row['field_code'] ?? ''));
                $fn = trim((string) ($row['fieldName'] ?? $row['field_name'] ?? ''));
                $ft = strtolower(trim((string) ($row['fieldType'] ?? $row['field_type'] ?? 'string')));
                $fnAgg = strtolower(trim((string) ($row['aggregateFunc'] ?? $row['aggregate_func'] ?? '')));
                $ac = trim((string) ($row['aliasCode'] ?? $row['alias_code'] ?? ''));
                $an = trim((string) ($row['aliasName'] ?? $row['alias_name'] ?? ''));
                if ($fc === '' && $fn === '') {
                    continue;
                }
                if ($fn === '') {
                    $fn = $fc;
                }
                if ($fc === '') {
                    $fc = $fn;
                }
                if ($ft === '') {
                    $ft = 'string';
                }
                if ($fnAgg === '') {
                    $fnAgg = 'count';
                }
                if ($ac === '') {
                    $ac = 'm_' . $i;
                }
                if ($an === '') {
                    $an = $ac;
                }
                $onid = trim((string) ($row['originNodeId'] ?? $row['origin_node_id'] ?? ''));
                $ofc = trim((string) ($row['originFieldCode'] ?? $row['origin_field_code'] ?? ''));
                $metrics[] = [
                    'field_code' => $fc,
                    'field_name' => $fn,
                    'field_type' => $ft,
                    'aggregate_func' => $fnAgg,
                    'alias_code' => $ac,
                    'alias_name' => $an,
                    'sort_order' => (int) ($row['sortOrder'] ?? $row['sort_order'] ?? $i),
                    'origin_node_id' => $onid !== '' ? $onid : null,
                    'origin_field_code' => $ofc !== '' ? $ofc : null,
                ];
            }
        }
        usort($metrics, fn ($a, $b) => $a['sort_order'] <=> $b['sort_order']);

        return ['groups' => $groups, 'metrics' => $metrics];
    }

    /**
     * @param  list<array<string, mixed>>  $groups
     * @param  list<array<string, mixed>>  $metrics
     * @return array{groupFields: list<array<string, mixed>>, metrics: list<array<string, mixed>>}
     */
    public function toClient(array $groups, array $metrics): array
    {
        $gf = [];
        foreach ($groups as $i => $g) {
            $onid = trim((string) ($g['origin_node_id'] ?? ''));
            $ofc = trim((string) ($g['origin_field_code'] ?? ''));
            $row = [
                'fieldCode' => (string) ($g['field_code'] ?? ''),
                'fieldName' => (string) ($g['field_name'] ?? ''),
                'fieldType' => (string) ($g['field_type'] ?? 'string'),
                'sortOrder' => (int) ($g['sort_order'] ?? $i),
            ];
            $gm = trim((string) ($g['group_mode'] ?? ''));
            if ($gm !== '') {
                $row['selectedGroupMode'] = $gm;
            }
            if ($onid !== '') {
                $row['originNodeId'] = $onid;
            }
            if ($ofc !== '') {
                $row['originFieldCode'] = $ofc;
            }
            $gf[] = $row;
        }
        $mf = [];
        foreach ($metrics as $i => $m) {
            $onid = trim((string) ($m['origin_node_id'] ?? ''));
            $ofc = trim((string) ($m['origin_field_code'] ?? ''));
            $row = [
                'fieldCode' => (string) ($m['field_code'] ?? ''),
                'fieldName' => (string) ($m['field_name'] ?? ''),
                'fieldType' => (string) ($m['field_type'] ?? 'string'),
                'aggregateFunc' => (string) ($m['aggregate_func'] ?? 'count'),
                'aliasCode' => (string) ($m['alias_code'] ?? ''),
                'aliasName' => (string) ($m['alias_name'] ?? ''),
                'sortOrder' => (int) ($m['sort_order'] ?? $i),
            ];
            if ($onid !== '') {
                $row['originNodeId'] = $onid;
            }
            if ($ofc !== '') {
                $row['originFieldCode'] = $ofc;
            }
            $mf[] = $row;
        }

        return ['groupFields' => $gf, 'metrics' => $mf];
    }
}
