<?php

namespace App\Services\Flow;

use App\Models\DfFlowNode;
use App\Models\DfNodeFilterConfig;

/**
 * 合并节点：按各分支上游预览列（含列设置重命名）解析输出列与分支映射，与前端 unionNodeConfig 语义对齐。
 *
 * @phpstan-type MappingRow array{output_key: string, branch_fields: list<string>}
 * @phpstan-type Shape array{columns: list<string>, rows: list<array<string, mixed>>}
 */
final class UnionUpstreamSchemaSync
{
    public function __construct(
        private readonly CleanNodeConfigNormalizer $cleanNormalizer = new CleanNodeConfigNormalizer,
        private readonly UnionNodeConfigNormalizer $unionNormalizer = new UnionNodeConfigNormalizer,
    ) {}

    /**
     * @param  list<Shape>  $branchShapes
     * @param  array<string, mixed>  $unionConfigJson
     * @param  iterable<int, DfFlowNode>  $branchNodes  与 $branchShapes 下标一致的入线来源节点
     * @return list<MappingRow>
     */
    public function resolveNormMaps(array $branchShapes, array $unionConfigJson, iterable $branchNodes): array
    {
        $branchCount = count($branchShapes);
        if ($branchCount < 1) {
            return [];
        }

        $saved = $this->unionNormalizer->toNormMaps($unionConfigJson, $branchCount);
        $rf = $unionConfigJson['result_fields'] ?? $unionConfigJson['resultFields'] ?? null;
        if (is_array($rf) && $rf !== [] && $saved !== []) {
            return $saved;
        }

        $branchCols = [];
        $alias = [];
        $i = 0;
        foreach ($branchNodes as $node) {
            $cols = $branchShapes[$i]['columns'] ?? [];
            $branchCols[$i] = is_array($cols) ? array_values(array_map('strval', $cols)) : [];
            if ($node instanceof DfFlowNode) {
                $t = (string) $node->node_type;
                if ($t === 'filter' || $t === 'field') {
                    foreach ($this->collectRenameAliases($node) as $from => $to) {
                        $alias[$from] = $to;
                    }
                }
            }
            $i++;
        }

        $targetKeys = $this->computeColumnOrder($branchCols);
        if ($targetKeys === []) {
            return [];
        }

        $targetSet = array_fill_keys($targetKeys, true);
        $existing = $this->unionNormalizer->toNormMaps($unionConfigJson, $branchCount);
        $idByTarget = [];

        foreach ($existing as $row) {
            $oldK = trim((string) ($row['output_key'] ?? ''));
            if ($oldK === '') {
                continue;
            }
            $canon = $this->resolveCanonicalKey($oldK, $alias, $targetSet) ?: (isset($targetSet[$oldK]) ? $oldK : '');
            if ($canon !== '' && ! isset($idByTarget[$canon])) {
                $idByTarget[$canon] = true;
            }
            $bf = $row['branch_fields'] ?? [];
            if (! is_array($bf)) {
                continue;
            }
            foreach ($bf as $bi => $src) {
                $src = trim((string) $src);
                if ($src === '') {
                    continue;
                }
                $cols = $branchCols[$bi] ?? [];
                if (in_array($src, $cols, true) && ! isset($idByTarget[$src])) {
                    $idByTarget[$src] = true;
                }
                $fromSrc = $this->resolveCanonicalKey($src, $alias, $targetSet);
                if ($fromSrc !== '' && ! isset($idByTarget[$fromSrc])) {
                    $idByTarget[$fromSrc] = true;
                }
            }
        }

        $out = [];
        foreach ($targetKeys as $key) {
            $bf = [];
            for ($bi = 0; $bi < $branchCount; $bi++) {
                $cols = $branchCols[$bi] ?? [];
                $bf[$bi] = in_array($key, $cols, true) ? $key : $this->matchColumnCaseInsensitive($key, $cols);
            }
            $out[] = ['output_key' => $key, 'branch_fields' => $bf];
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private function collectRenameAliases(DfFlowNode $node): array
    {
        $payload = is_array($node->config_json) ? $node->config_json : [];
        $nodeId = (int) ($node->id ?? 0);
        if ($nodeId > 0) {
            $fc = DfNodeFilterConfig::query()->where('node_id', $nodeId)->first();
            if ($fc instanceof DfNodeFilterConfig) {
                $clean = is_array($fc->clean_rules_json) ? $fc->clean_rules_json : [];
                $payload = array_merge($payload, $clean);
            }
        }
        $norm = $this->cleanNormalizer->normalize($payload);
        $aliases = [];
        foreach ($norm['selected_fields'] as $f) {
            if (! ($f['enabled'] ?? true)) {
                continue;
            }
            $name = trim((string) ($f['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $src = trim((string) ($f['source_column'] ?? ''));
            $code = trim((string) ($f['field_code'] ?? ''));
            if ($src !== '') {
                $aliases[$src] = $name;
            }
            if ($code !== '') {
                $aliases[$code] = $name;
            }
            $aliases[$name] = $name;
        }
        foreach ($norm['formula_fields'] as $ff) {
            $nm = trim((string) ($ff['name'] ?? ''));
            if ($nm !== '') {
                $aliases[$nm] = $nm;
            }
        }

        return $aliases;
    }

    /**
     * @param  list<list<string>>  $branchColumnLists
     * @return list<string>
     */
    private function computeColumnOrder(array $branchColumnLists): array
    {
        $seen = [];
        $out = [];
        foreach ($branchColumnLists as $cols) {
            foreach ($cols as $c) {
                $k = trim((string) $c);
                if ($k === '' || isset($seen[$k])) {
                    continue;
                }
                $seen[$k] = true;
                $out[] = $k;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $alias
     * @param  array<string, true>  $targetSet
     */
    private function resolveCanonicalKey(string $key, array $alias, array $targetSet): string
    {
        $k = trim($key);
        if ($k === '') {
            return '';
        }
        if (isset($targetSet[$k])) {
            return $k;
        }
        $cur = $k;
        $visited = [];
        for ($i = 0; $i < 12; $i++) {
            if (isset($visited[$cur])) {
                break;
            }
            $visited[$cur] = true;
            if (! isset($alias[$cur])) {
                break;
            }
            $next = trim((string) $alias[$cur]);
            if ($next === '' || $next === $cur) {
                break;
            }
            $cur = $next;
            if (isset($targetSet[$cur])) {
                return $cur;
            }
        }

        return '';
    }

    /**
     * @param  list<string>  $cols
     */
    private function matchColumnCaseInsensitive(string $key, array $cols): string
    {
        $lower = strtolower($key);
        foreach ($cols as $c) {
            if (strtolower((string) $c) === $lower) {
                return (string) $c;
            }
        }

        return '';
    }
}
