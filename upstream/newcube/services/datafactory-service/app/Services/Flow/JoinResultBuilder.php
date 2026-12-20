<?php

namespace App\Services\Flow;

/**
 * 与前端 FlowDesignerPage buildJoinPreviewByConfig 对齐的内存关联实现。
 *
 * JOIN key 使用 DF-003 契约（SQL-like null + 类型感知等值），与 Deduplicate 独立。
 */
final class JoinResultBuilder
{
    /**
     * @param  list<string>  $leftCols
     * @param  list<array<string, mixed>>  $leftRows
     * @param  list<string>  $rightCols
     * @param  list<array<string, mixed>>  $rightRows
     * @param  'inner'|'left'|'right'|'full'  $joinType
     * @param  list<array{leftField: string, rightField: string}>  $conds
     * @param  list<string>|null  $visibleFields  为 null 表示不过滤列；空数组表示与前端「无 join_visible」时一致（全量列）
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    public function build(
        array $leftCols,
        array $leftRows,
        array $rightCols,
        array $rightRows,
        string $joinType,
        array $conds,
        ?array $visibleFields,
    ): array {
        $joinType = in_array($joinType, ['inner', 'left', 'right', 'full'], true) ? $joinType : 'inner';
        $conds = array_values(array_filter($conds, fn ($c) => is_array($c)
            && trim((string) ($c['leftField'] ?? '')) !== ''
            && trim((string) ($c['rightField'] ?? '')) !== ''));

        if ($conds === []) {
            return ['columns' => [], 'rows' => []];
        }

        $leftCols = array_map('strval', $leftCols);
        $rightCols = array_map('strval', $rightCols);

        if ($leftCols === [] && $rightCols === []) {
            return ['columns' => [], 'rows' => []];
        }

        $rightRenameMap = [];
        foreach ($rightCols as $c) {
            $rightRenameMap[$c] = in_array($c, $leftCols, true) ? $c . '_right' : $c;
        }

        $mergedColumns = $leftCols;
        foreach ($rightCols as $c) {
            $mergedColumns[] = $rightRenameMap[$c];
        }

        if ($leftRows === [] && $rightRows === []) {
            return $this->applyVisibleColumns($mergedColumns, [], $visibleFields);
        }

        $leftFields = [];
        $rightFields = [];
        foreach ($conds as $cond) {
            $leftFields[] = (string) ($cond['leftField'] ?? '');
            $rightFields[] = (string) ($cond['rightField'] ?? '');
        }

        /** @var array<string, list<array{row: array<string, mixed>, idx: int}>> $rightIndex */
        $rightIndex = [];
        foreach ($rightRows as $idx => $r) {
            $rArr = PreviewRowNormalizer::toAssociativeArray($r);
            $k = $this->makeJoinKey($rArr, $rightFields);
            if ($k === null) {
                continue;
            }
            $rightIndex[$k] ??= [];
            $rightIndex[$k][] = ['row' => $rArr, 'idx' => $idx];
        }

        $buildRow = function (?array $l, ?array $r) use ($leftCols, $rightCols, $rightRenameMap): array {
            $out = [];
            foreach ($leftCols as $c) {
                $out[$c] = $l !== null ? ($l[$c] ?? null) : null;
            }
            foreach ($rightCols as $c) {
                $alias = $rightRenameMap[$c];
                $out[$alias] = $r !== null ? ($r[$c] ?? null) : null;
            }

            return $out;
        };

        $rows = [];
        $matchedRight = [];
        foreach ($leftRows as $l) {
            $lArr = PreviewRowNormalizer::toAssociativeArray($l);
            $k = $this->makeJoinKey($lArr, $leftFields);
            if ($k === null) {
                if ($joinType === 'left' || $joinType === 'full') {
                    $rows[] = $buildRow($lArr, null);
                }

                continue;
            }
            $matches = $rightIndex[$k] ?? [];
            if ($matches !== []) {
                foreach ($matches as $m) {
                    $rows[] = $buildRow($lArr, $m['row']);
                    $matchedRight[$m['idx']] = true;
                }
            } elseif ($joinType === 'left' || $joinType === 'full') {
                $rows[] = $buildRow($lArr, null);
            }
        }

        if ($joinType === 'right' || $joinType === 'full') {
            foreach ($rightRows as $idx => $r) {
                if (empty($matchedRight[$idx])) {
                    $rows[] = $buildRow(null, PreviewRowNormalizer::toAssociativeArray($r));
                }
            }
        }

        return $this->applyVisibleColumns($mergedColumns, $rows, $visibleFields);
    }

    /**
     * @param  list<string>  $fields
     * @param  array<string, mixed>  $row
     */
    private function makeJoinKey(array $row, array $fields): ?string
    {
        $parts = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $row)) {
                return null;
            }
            $v = $row[$field];
            if ($v === null) {
                return null;
            }
            $parts[] = $this->canonicalJoinScalar($v);
        }
        $json = json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return is_string($json) ? $json : null;
    }

    /**
     * @return array{0: 'b'|'n'|'s', 1: string}
     */
    private function canonicalJoinScalar(mixed $value): array
    {
        if (is_bool($value)) {
            return ['b', $value ? 'true' : 'false'];
        }
        if (is_int($value)) {
            return ['n', (string) $value];
        }
        if (is_float($value)) {
            if (! is_finite($value)) {
                return ['s', 'nan'];
            }
            if (floor($value) == $value && abs($value) < 1e15) {
                return ['n', (string) (int) $value];
            }
            $encoded = json_encode($value);

            return ['n', is_string($encoded) ? $encoded : (string) $value];
        }
        if ($value instanceof \DateTimeInterface) {
            return ['s', $value->format('c')];
        }
        if (is_string($value)) {
            if ($value === 'true' || $value === 'false') {
                return ['b', $value];
            }
            if (preg_match('/^-?(0|[1-9]\d*)$/', $value) === 1) {
                return ['n', $value];
            }

            return ['s', $value];
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return ['s', is_string($json) ? $json : ''];
    }

    /**
     * @param  list<string>  $mergedColumns
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>|null  $visibleFields
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    private function applyVisibleColumns(array $mergedColumns, array $rows, ?array $visibleFields): array
    {
        if ($visibleFields === null || count($visibleFields) === 0) {
            return ['columns' => $mergedColumns, 'rows' => $rows];
        }
        $visibleSet = array_fill_keys(array_map('strval', $visibleFields), true);
        $visibleCols = [];
        foreach ($mergedColumns as $c) {
            if (isset($visibleSet[$c])) {
                $visibleCols[] = $c;
            }
        }
        $filtered = [];
        foreach ($rows as $row) {
            $line = [];
            foreach ($visibleCols as $c) {
                $line[$c] = $row[$c] ?? null;
            }
            $filtered[] = $line;
        }

        return ['columns' => $visibleCols, 'rows' => $filtered];
    }
}
