<?php

namespace App\Services\Flow;

use App\Models\DfDataSourceField;
use App\Models\DfFlowEdge;
use App\Models\DfFlowNode;
use App\Models\DfNodeAggregateConfig;
use App\Models\DfNodeFilterConfig;
use App\Models\DfNodeInputConfig;
use App\Models\DfNodeJoinConfig;

/**
 * Walk the flow graph from an output node and infer the final type of each visible column.
 */
final class OutputColumnTypeResolver
{
    public function __construct(
        private readonly OutputPhysicalColumnNaming $columnNaming,
        private readonly UnionNodeConfigNormalizer $unionConfigNormalizer = new UnionNodeConfigNormalizer,
        private readonly CleanNodeConfigNormalizer $cleanNormalizer = new CleanNodeConfigNormalizer,
        private readonly AggregateNodeConfigNormalizer $aggregateNormalizer = new AggregateNodeConfigNormalizer,
        private readonly MultiJoinNodeConfigNormalizer $multiJoinNormalizer = new MultiJoinNodeConfigNormalizer,
    ) {}

    /**
     * @param  list<string>|null  $visibleLabels
     * @return list<array{
     *   field: string,
     *   label: string,
     *   origin_field: string|null,
     *   field_type: string,
     *   mysql_type: string,
     *   sort: int,
     *   checked: bool,
     *   physical_column: string
     * }>
     */
    public function resolveForOutputNode(int $appId, int $flowId, int $outputNodeId, ?array $visibleLabels): array
    {
        $outputNode = DfFlowNode::query()
            ->where('id', $outputNodeId)
            ->where('flow_id', $flowId)
            ->first();
        if (! $outputNode || $outputNode->node_type !== 'output') {
            return [];
        }

        $inEdge = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $outputNode->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->first();
        if (! $inEdge) {
            return [];
        }

        $stack = [];
        $upstream = $this->resolveForNodeId($flowId, (int) $inEdge->from_node_id, $stack);
        $picked = $this->pickVisible($upstream, $visibleLabels);

        return $this->finalize($picked);
    }

    /**
     * @param  list<int>  $stack
     * @return list<array{field: string, label: string, origin_field: string|null, field_type: string}>
     */
    private function resolveForNodeId(int $flowId, int $nodeId, array &$stack): array
    {
        if (in_array($nodeId, $stack, true)) {
            return [];
        }
        $node = DfFlowNode::query()
            ->where('id', $nodeId)
            ->where('flow_id', $flowId)
            ->first();
        if (! $node) {
            return [];
        }
        $stack[] = $nodeId;
        try {
            $t = (string) $node->node_type;

            return match ($t) {
                'input' => $this->fromInput($node),
                'join' => $this->fromJoin($flowId, $node, $stack),
                'union' => $this->fromUnion($flowId, $node, $stack),
                'multi_join' => $this->fromMultiJoin($flowId, $node, $stack),
                'aggregate' => $this->fromAggregate($flowId, $node, $stack),
                'filter', 'field' => $this->fromClean($flowId, $node, $stack),
                'row_filter', 'dedupe' => $this->passthroughFirstUpstream($flowId, $node, $stack),
                default => [],
            };
        } finally {
            array_pop($stack);
        }
    }

    /**
     * @return list<array{field: string, label: string, origin_field: string|null, field_type: string}>
     */
    private function fromInput(DfFlowNode $node): array
    {
        $ic = DfNodeInputConfig::query()->where('node_id', $node->id)->first();
        if (! $ic) {
            return [];
        }
        $fields = DfDataSourceField::query()
            ->where('data_source_id', (int) $ic->data_source_id)
            ->where('object_id', (int) $ic->object_id)
            ->where('status', 1)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get();
        if ($fields->isEmpty()) {
            return [];
        }

        $all = [];
        foreach ($fields as $f) {
            $name = trim((string) $f->field_name);
            $code = trim((string) $f->field_code);
            $label = $name !== '' ? $name : $code;
            if ($label === '') {
                continue;
            }
            $all[] = $this->makeCol(
                $label,
                (string) ($f->field_type ?? 'string'),
                $code !== '' ? $code : null,
                $label,
            );
        }

        $sel = $ic && is_array($ic->select_fields_json) ? array_map('strval', $ic->select_fields_json) : [];
        if ($sel === []) {
            return $all;
        }

        $byName = [];
        $byCode = [];
        foreach ($all as $c) {
            $byName[$c['field']] = $c;
            if ($c['origin_field'] !== null && $c['origin_field'] !== '') {
                $byCode[$c['origin_field']] = $c;
            }
        }
        $out = [];
        $seen = [];
        foreach ($sel as $token) {
            $t = trim((string) $token);
            if ($t === '') {
                continue;
            }
            $hit = $byName[$t] ?? $byCode[$t] ?? null;
            if ($hit === null) {
                continue;
            }
            $k = $hit['field'];
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;
            $out[] = $hit;
        }

        return $out !== [] ? $out : $all;
    }

    /**
     * @param  list<int>  $stack
     * @return list<array{field: string, label: string, origin_field: string|null, field_type: string}>
     */
    private function fromClean(int $flowId, DfFlowNode $node, array &$stack): array
    {
        $up = $this->passthroughFirstUpstream($flowId, $node, $stack);
        $payload = is_array($node->config_json) ? $node->config_json : [];
        $fc = DfNodeFilterConfig::query()->where('node_id', $node->id)->first();
        if ($fc instanceof DfNodeFilterConfig) {
            $clean = is_array($fc->clean_rules_json) ? $fc->clean_rules_json : [];
            $payload = array_merge($payload, $clean);
        }
        $norm = $this->cleanNormalizer->normalize($payload);
        if ($this->cleanNormalizer->isPassthrough($norm)) {
            return $up;
        }

        $enabledSelected = [];
        foreach ($norm['selected_fields'] as $f) {
            if ($f['enabled'] ?? true) {
                $enabledSelected[] = $f;
            }
        }
        $hasFormulas = $norm['formula_fields'] !== [];
        if ($enabledSelected === [] && ! $hasFormulas) {
            return $up;
        }

        $out = [];
        foreach ($this->cleanNormalizer->orderedOutputItems($norm) as $it) {
            if ($it['kind'] === 'source') {
                $f = $it['field'];
                $name = (string) ($f['name'] ?? '');
                if ($name === '') {
                    continue;
                }
                $src = (string) ($f['source_column'] ?? $f['field_code'] ?? '');
                $upCol = $this->lookup($up, $src) ?? $this->lookup($up, $name);
                $userType = strtolower(trim((string) ($f['type'] ?? '')));
                $type = $userType !== '' ? $userType : ($upCol['field_type'] ?? 'string');
                $out[] = $this->makeCol(
                    $name,
                    $type,
                    $upCol['origin_field'] ?? ($src !== '' ? $src : null),
                    $name,
                );

                continue;
            }
            $ff = $it['field'];
            $kind = strtolower(trim((string) ($ff['calc_kind'] ?? 'formula')));
            if ($kind === 'rank' || $kind === 'cumulative') {
                continue;
            }
            $fn = (string) ($ff['name'] ?? '');
            if ($fn === '') {
                continue;
            }
            $out[] = $this->makeCol($fn, (string) ($ff['type'] ?? 'string'), null, $fn);
        }

        return $out;
    }

    /**
     * @param  list<int>  $stack
     * @return list<array{field: string, label: string, origin_field: string|null, field_type: string}>
     */
    private function fromJoin(int $flowId, DfFlowNode $node, array &$stack): array
    {
        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $node->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->limit(2)
            ->get();
        if ($incoming->count() < 2) {
            return [];
        }
        $left = $this->resolveForNodeId($flowId, (int) $incoming[0]->from_node_id, $stack);
        $right = $this->resolveForNodeId($flowId, (int) $incoming[1]->from_node_id, $stack);
        $used = [];
        foreach ($left as $c) {
            $used[$c['field']] = true;
        }
        $out = $left;
        foreach ($right as $c) {
            $name = $this->uniqueJoinFieldName((string) $c['field'], $used);
            $label = (string) ($c['label'] !== '' ? $c['label'] : $c['field']);
            $out[] = $this->makeCol($name, $c['field_type'], $c['origin_field'], $label);
        }

        $jc = DfNodeJoinConfig::query()->where('node_id', $node->id)->first();
        $visible = $jc && is_array($jc->select_fields_json) ? array_map('strval', $jc->select_fields_json) : [];
        if ($visible === []) {
            return $out;
        }

        return $this->pickVisible($out, $visible);
    }

    /**
     * @param  list<int>  $stack
     * @return list<array{field: string, label: string, origin_field: string|null, field_type: string}>
     */
    private function fromUnion(int $flowId, DfFlowNode $node, array &$stack): array
    {
        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $node->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get();
        if ($incoming->count() < 2) {
            return [];
        }
        $branches = [];
        foreach ($incoming as $edge) {
            $branches[] = $this->resolveForNodeId($flowId, (int) $edge->from_node_id, $stack);
        }
        $cfg = is_array($node->config_json) ? $node->config_json : [];
        $maps = $this->unionConfigNormalizer->toNormMaps($cfg, count($branches));
        $out = [];
        foreach ($maps as $row) {
            $ok = trim((string) ($row['output_key'] ?? ''));
            if ($ok === '') {
                continue;
            }
            $types = [];
            $origin = null;
            $bf = is_array($row['branch_fields'] ?? null) ? $row['branch_fields'] : [];
            foreach ($branches as $i => $cols) {
                $src = trim((string) ($bf[$i] ?? ''));
                if ($src === '') {
                    continue;
                }
                $hit = $this->lookup($cols, $src);
                if ($hit === null) {
                    continue;
                }
                $types[] = $hit['field_type'];
                if ($origin === null) {
                    $origin = $hit['origin_field'];
                }
            }
            $type = 'string';
            if ($types !== []) {
                $uniq = array_values(array_unique($types));
                $type = count($uniq) === 1 ? $uniq[0] : 'string';
            }
            $out[] = $this->makeCol($ok, $type, $origin, $ok);
        }

        return $out;
    }

    /**
     * @param  list<int>  $stack
     * @return list<array{field: string, label: string, origin_field: string|null, field_type: string}>
     */
    private function fromAggregate(int $flowId, DfFlowNode $node, array &$stack): array
    {
        $up = $this->passthroughFirstUpstream($flowId, $node, $stack);
        $ac = DfNodeAggregateConfig::query()->where('node_id', $node->id)->first();
        $payload = is_array($node->config_json) ? $node->config_json : [];
        if ($ac) {
            $payload = array_merge($payload, [
                'groupFields' => is_array($ac->group_fields_json) ? $ac->group_fields_json : [],
                'metrics' => is_array($ac->aggregate_fields_json) ? $ac->aggregate_fields_json : [],
            ]);
        }
        $norm = $this->aggregateNormalizer->normalize($payload);
        $out = [];
        foreach ($norm['groups'] as $g) {
            $name = (string) ($g['field_name'] ?? $g['field_code'] ?? '');
            if ($name === '') {
                continue;
            }
            $hit = $this->lookup($up, $name)
                ?? $this->lookup($up, (string) ($g['field_code'] ?? ''));
            $out[] = $this->makeCol(
                $name,
                $hit['field_type'] ?? 'string',
                $hit['origin_field'] ?? ((string) ($g['field_code'] ?? '') !== '' ? (string) $g['field_code'] : null),
                $name,
            );
        }
        foreach ($norm['metrics'] as $m) {
            $alias = (string) ($m['alias_name'] ?? $m['alias_code'] ?? '');
            if ($alias === '') {
                continue;
            }
            $out[] = $this->makeCol(
                $alias,
                $this->aggregateMetricType((string) ($m['aggregate_func'] ?? '')),
                (string) ($m['field_code'] ?? '') !== '' ? (string) $m['field_code'] : null,
                $alias,
            );
        }

        return $out;
    }

    /**
     * @param  list<int>  $stack
     * @return list<array{field: string, label: string, origin_field: string|null, field_type: string}>
     */
    private function fromMultiJoin(int $flowId, DfFlowNode $node, array &$stack): array
    {
        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $node->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->get();
        if ($incoming->count() < 2) {
            return [];
        }
        $branches = [];
        foreach ($incoming as $e) {
            $branches[] = $this->resolveForNodeId($flowId, (int) $e->from_node_id, $stack);
        }
        $cfg = is_array($node->config_json) ? $node->config_json : [];
        $norm = $this->multiJoinNormalizer->normalize($cfg, count($branches));
        $out = [];
        $seen = [];
        foreach ($norm['dimensions'] as $d) {
            $code = trim((string) ($d['dimension_code'] !== '' ? $d['dimension_code'] : $d['dimension_name']));
            if ($code === '' || isset($seen[$code])) {
                continue;
            }
            $seen[$code] = true;
            $type = 'string';
            $origin = null;
            $fields = is_array($d['fields'] ?? null) ? $d['fields'] : [];
            foreach ($branches as $i => $cols) {
                $src = trim((string) ($fields[$i] ?? ''));
                if ($src === '') {
                    continue;
                }
                $hit = $this->lookup($cols, $src);
                if ($hit !== null) {
                    $type = $hit['field_type'];
                    $origin = $hit['origin_field'];
                    break;
                }
            }
            $out[] = $this->makeCol($code, $type, $origin, $code);
        }
        $compiled = $this->multiJoinNormalizer->compileMeasures($norm['measures'], $norm['source_labels'] ?? []);
        $userOuts = [];
        foreach ($compiled['users'] as $u) {
            $name = trim((string) ($u['output'] ?? ''));
            if ($name === '' || isset($userOuts[$name])) {
                continue;
            }
            $userOuts[$name] = true;
            $kind = strtolower(trim((string) ($u['kind'] ?? 'source')));
            $type = 'number';
            if ($kind !== 'formula') {
                $eval = trim((string) ($u['evalExpr'] ?? ''));
                foreach ($compiled['sources'] as $src) {
                    if ((string) ($src['key'] ?? '') !== $eval) {
                        continue;
                    }
                    $type = $this->aggregateMetricType((string) ($src['aggregate'] ?? 'sum'));
                    break;
                }
            }
            $out[] = $this->makeCol($name, $type, null, $name);
        }

        return $out;
    }

    /**
     * @param  list<int>  $stack
     * @return list<array{field: string, label: string, origin_field: string|null, field_type: string}>
     */
    private function passthroughFirstUpstream(int $flowId, DfFlowNode $node, array &$stack): array
    {
        $incoming = DfFlowEdge::query()
            ->where('flow_id', $flowId)
            ->where('to_node_id', $node->id)
            ->orderBy('sort_no')
            ->orderBy('id')
            ->first();
        if (! $incoming) {
            return [];
        }

        return $this->resolveForNodeId($flowId, (int) $incoming->from_node_id, $stack);
    }

    private function aggregateMetricType(string $func): string
    {
        $fn = strtolower(trim($func));
        if ($fn === 'count' || $fn === 'count_distinct') {
            return FieldTypeToMysql::TYPE_INTEGER;
        }

        return FieldTypeToMysql::TYPE_NUMBER;
    }

    /**
     * @param  list<array{field: string, label: string, origin_field: string|null, field_type: string}>  $cols
     * @return array{field: string, label: string, origin_field: string|null, field_type: string}|null
     */
    private function lookup(array $cols, string $name): ?array
    {
        $n = trim($name);
        if ($n === '') {
            return null;
        }
        foreach ($cols as $c) {
            if ($c['field'] === $n || $c['label'] === $n || ($c['origin_field'] ?? '') === $n) {
                return $c;
            }
        }

        return null;
    }

    /**
     * @return array{field: string, label: string, origin_field: string|null, field_type: string}
     */
    private function makeCol(string $field, string $type, ?string $origin, string $label): array
    {
        return [
            'field' => $field,
            'label' => $label,
            'origin_field' => $origin !== null && $origin !== '' ? $origin : null,
            'field_type' => FieldTypeToMysql::normalize($type),
        ];
    }

    /**
     * @param  list<array{field: string, label: string, origin_field: string|null, field_type: string}>  $cols
     * @param  list<string>|null  $visible
     * @return list<array{field: string, label: string, origin_field: string|null, field_type: string}>
     */
    private function pickVisible(array $cols, ?array $visible): array
    {
        if ($visible === null || $visible === []) {
            return $cols;
        }
        $byField = [];
        foreach ($cols as $c) {
            $byField[$c['field']] = $c;
        }
        $out = [];
        $seenToken = [];
        $seenField = [];
        foreach ($visible as $raw) {
            $token = trim((string) $raw);
            if ($token === '' || isset($seenToken[$token])) {
                continue;
            }
            $seenToken[$token] = true;
            $hit = $byField[$token] ?? $this->lookup($cols, $token);
            if ($hit !== null) {
                $display = (string) (($hit['label'] ?? '') !== '' ? $hit['label'] : $hit['field']);
                $origin = $hit['origin_field'] ?? (($hit['field'] !== $token) ? $hit['field'] : null);
                if (isset($seenField[$token])) {
                    continue;
                }
                $seenField[$token] = true;
                $out[] = $this->makeCol($token, $hit['field_type'], $origin, $display);
            } else {
                if (isset($seenField[$token])) {
                    continue;
                }
                $seenField[$token] = true;
                $out[] = $this->makeCol($token, FieldTypeToMysql::TYPE_STRING, null, $token);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, true>  $used
     */
    private function uniqueJoinFieldName(string $name, array &$used): string
    {
        $name = trim($name);
        if ($name === '') {
            $name = 'col';
        }
        if (! isset($used[$name])) {
            $used[$name] = true;

            return $name;
        }
        $base = $name.'_right';
        $candidate = $base;
        $n = 2;
        while (isset($used[$candidate])) {
            $candidate = $base.$n;
            $n++;
        }
        $used[$candidate] = true;

        return $candidate;
    }

    /**
     * @param  list<array{field: string, label: string, origin_field: string|null, field_type: string}>  $cols
     * @return list<array{
     *   field: string,
     *   label: string,
     *   origin_field: string|null,
     *   field_type: string,
     *   mysql_type: string,
     *   sort: int,
     *   checked: bool,
     *   physical_column: string
     * }>
     */
    private function finalize(array $cols): array
    {
        $seeds = [];
        foreach ($cols as $c) {
            $field = trim((string) $c['field']);
            $seeds[] = $field !== '' ? $field : (string) ($c['label'] ?? 'col');
        }
        $physList = $this->columnNaming->uniquePhysicalNames($seeds);
        $usedPhys = [];
        $out = [];
        foreach ($cols as $i => $c) {
            $type = FieldTypeToMysql::applyCodeLikeOverride(
                $c['field_type'],
                $c['label'],
                $c['field'],
            );
            $phys = (string) ($physList[$i] ?? '');
            if ($phys === '' || isset($usedPhys[$phys])) {
                $autoIdx = is_numeric(substr($phys, 2)) ? ((int) substr($phys, 2)) + 1 : $i;
                do {
                    $phys = 'c_'.$autoIdx;
                    $autoIdx++;
                } while (isset($usedPhys[$phys]));
            }
            $usedPhys[$phys] = true;
            $out[] = [
                'field' => $c['field'],
                'label' => $c['label'],
                'origin_field' => $c['origin_field'],
                'field_type' => $type,
                'mysql_type' => FieldTypeToMysql::mysqlType($type),
                'sort' => $i,
                'checked' => true,
                'physical_column' => $phys,
            ];
        }

        $out = array_slice($out, 0, 80);
        foreach ($out as $i => $row) {
            $out[$i]['sort'] = $i;
        }

        return $out;
    }
}
