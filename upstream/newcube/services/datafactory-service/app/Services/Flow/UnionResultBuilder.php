<?php

namespace App\Services\Flow;

/**
 * 纵向拼接（UNION ALL 语义）：按「输出列 ↔ 各分支源字段」将多路形状上下堆叠。
 *
 * @phpstan-type Shape array{columns: list<string>, rows: list<array<string, mixed>>}
 * @phpstan-type MappingRow array{output_key: string, branch_fields: list<string>}
 * @phpstan-type BuildOptions array{
 *   empty_fill?: 'null'|'empty_string',
 *   dedupe_enabled?: bool,
 *   dedupe_fields?: list<string>
 * }
 */
final class UnionResultBuilder
{
    /**
     * @param  list<Shape>  $branchShapes  与画布入线顺序一致（sort_no、id）
     * @param  list<MappingRow>  $mappings  每行定义一个输出列在各分支上的源字段名；空字符串表示该分支此列无映射
     * @param  BuildOptions  $options
     * @return Shape
     */
    public function build(array $branchShapes, array $mappings, array $options = []): array
    {
        if ($branchShapes === [] || $mappings === []) {
            return ['columns' => [], 'rows' => []];
        }

        $emptyFill = ($options['empty_fill'] ?? 'null') === 'empty_string' ? 'empty_string' : 'null';
        $dedupeEnabled = (bool) ($options['dedupe_enabled'] ?? false);
        $dedupeFields = $options['dedupe_fields'] ?? [];
        if (! is_array($dedupeFields)) {
            $dedupeFields = [];
        }
        $dedupeFields = array_values(array_filter(array_map(fn ($v) => trim((string) $v), $dedupeFields)));

        $branchCount = count($branchShapes);
        $outColumns = [];
        $normMaps = [];
        foreach ($mappings as $map) {
            $ok = trim((string) ($map['output_key'] ?? ''));
            if ($ok === '') {
                continue;
            }
            $bf = $map['branch_fields'] ?? [];
            if (! is_array($bf)) {
                $bf = [];
            }
            $bf = array_values(array_map(fn ($v) => trim((string) $v), $bf));
            if (count($bf) < $branchCount) {
                $bf = array_pad($bf, $branchCount, '');
            } elseif (count($bf) > $branchCount) {
                $bf = array_slice($bf, 0, $branchCount);
            }
            $outColumns[] = $ok;
            $normMaps[] = ['output_key' => $ok, 'branch_fields' => $bf];
        }

        if ($normMaps === []) {
            return ['columns' => [], 'rows' => []];
        }

        $rows = [];
        foreach ($branchShapes as $bi => $shape) {
            foreach ($shape['rows'] as $row) {
                $rowArr = PreviewRowNormalizer::toAssociativeArray($row);
                $line = [];
                foreach ($normMaps as $map) {
                    $key = $map['output_key'];
                    $srcField = $map['branch_fields'][$bi] ?? '';
                    $picked = $srcField === '' ? null : $this->pickCell($rowArr, $srcField);
                    $line[$key] = $this->applyEmptyFill($picked, $emptyFill);
                }
                $rows[] = $line;
            }
        }

        if ($dedupeEnabled && $dedupeFields !== []) {
            $rows = $this->dedupeRows($rows, $dedupeFields);
        }

        return ['columns' => $outColumns, 'rows' => $rows];
    }

    /**
     * @param  array<string|int, mixed>  $row
     */
    private function pickCell(array $row, string $fieldKey): mixed
    {
        $k = trim($fieldKey);
        if ($k === '') {
            return null;
        }
        if (array_key_exists($k, $row)) {
            return $row[$k];
        }
        $lower = strtolower($k);
        foreach ($row as $rk => $v) {
            if (is_string($rk) && strtolower($rk) === $lower) {
                return $v;
            }
        }
        foreach ($row as $rk => $v) {
            if (is_string($rk) && trim($rk) === $k) {
                return $v;
            }
        }

        return null;
    }

    private function applyEmptyFill(mixed $value, string $emptyFill): mixed
    {
        if ($value !== null) {
            return $value;
        }

        return $emptyFill === 'empty_string' ? '' : null;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $fieldKeys  输出列名
     * @return list<array<string, mixed>>
     */
    private function dedupeRows(array $rows, array $fieldKeys): array
    {
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $parts = [];
            foreach ($fieldKeys as $fc) {
                $v = $this->pickCell($row, $fc);
                $parts[] = $v === null ? '' : (string) $v;
            }
            $key = implode("\u{001E}", $parts);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $row;
        }

        return $out;
    }
}
