<?php

namespace App\Services\Flow;

/**
 * 将合并节点 config_json 规范为 {@see UnionResultBuilder} 所需的行式映射。
 * 支持新结构（result_fields + source_mappings）与旧结构（union_column_mappings）。
 */
final class UnionNodeConfigNormalizer
{
    /**
     * @param  array<string, mixed>  $cfg  union 节点的 config_json
     * @return list<array{output_key: string, branch_fields: list<string>}>
     */
    public function toNormMaps(array $cfg, int $branchCount): array
    {
        if ($branchCount < 1) {
            return [];
        }

        $resultFields = $cfg['result_fields'] ?? $cfg['resultFields'] ?? null;
        $sourceMaps = $cfg['source_mappings'] ?? $cfg['sourceMappings'] ?? null;

        if (is_array($resultFields) && $resultFields !== [] && is_array($sourceMaps) && $sourceMaps !== []) {
            return $this->fromNewFormat($resultFields, $sourceMaps, $branchCount);
        }

        $legacy = $cfg['union_column_mappings'] ?? $cfg['unionColumnMappings'] ?? [];

        return $this->fromLegacyMappings(is_array($legacy) ? $legacy : [], $branchCount);
    }

    /**
     * @param  list<mixed>  $resultFields
     * @param  list<mixed>  $sourceMaps
     * @return list<array{output_key: string, branch_fields: list<string>}>
     */
    private function fromNewFormat(array $resultFields, array $sourceMaps, int $branchCount): array
    {
        /** @var array<int, array<string, string>> $byBranch */
        $byBranch = [];
        foreach ($sourceMaps as $sm) {
            if (! is_array($sm)) {
                continue;
            }
            $bi = (int) ($sm['branch_index'] ?? $sm['branchIndex'] ?? -1);
            if ($bi < 0 || $bi >= $branchCount) {
                continue;
            }
            $fm = $sm['field_map'] ?? $sm['fieldMap'] ?? [];
            $byBranch[$bi] = is_array($fm) ? $this->stringifyFieldMap($fm) : [];
        }

        $norm = [];
        foreach ($resultFields as $rf) {
            if (! is_array($rf)) {
                continue;
            }
            $key = trim((string) ($rf['key'] ?? $rf['output_key'] ?? $rf['outputKey'] ?? ''));
            if ($key === '') {
                continue;
            }
            $branchFields = [];
            for ($i = 0; $i < $branchCount; $i++) {
                $map = $byBranch[$i] ?? [];
                $branchFields[] = isset($map[$key]) ? trim((string) $map[$key]) : '';
            }
            $norm[] = ['output_key' => $key, 'branch_fields' => $branchFields];
        }

        return $norm;
    }

    /**
     * @param  array<string, string>  $fm
     * @return array<string, string>
     */
    private function stringifyFieldMap(array $fm): array
    {
        $out = [];
        foreach ($fm as $k => $v) {
            $out[(string) $k] = trim((string) $v);
        }

        return $out;
    }

    /**
     * @param  list<mixed>  $rawMaps
     * @return list<array{output_key: string, branch_fields: list<string>}>
     */
    private function fromLegacyMappings(array $rawMaps, int $branchCount): array
    {
        $normMaps = [];
        foreach ($rawMaps as $row) {
            if (! is_array($row)) {
                continue;
            }
            $ok = trim((string) ($row['output_key'] ?? $row['outputKey'] ?? ''));
            if ($ok === '') {
                continue;
            }
            $bf = $row['branch_fields'] ?? $row['branchFields'] ?? [];
            if (! is_array($bf)) {
                $bf = [];
            }
            $bf = array_values(array_map(fn ($v) => trim((string) $v), $bf));
            if (count($bf) < $branchCount) {
                $bf = array_pad($bf, $branchCount, '');
            } elseif (count($bf) > $branchCount) {
                $bf = array_slice($bf, 0, $branchCount);
            }
            $normMaps[] = ['output_key' => $ok, 'branch_fields' => $bf];
        }

        return $normMaps;
    }
}
