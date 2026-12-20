<?php

namespace App\Services\Flow;

/**
 * 含子表 Excel 导入：关联/预览时按「是否勾选子表字段」决定扁平行或主表行粒度。
 */
final class PreviewSubtableJoinHelper
{
    /**
     * @param  array<string, mixed>|null  $layout
     * @param  list<string>  $previewColumns
     * @return list<string>
     */
    public function resolveSubtableColumnLabels(?array $layout, array $previewColumns): array
    {
        if ($layout === null || $previewColumns === []) {
            return [];
        }

        $subFieldsRaw = $layout['sub_fields'] ?? $layout['subFields'] ?? null;
        if (is_array($subFieldsRaw) && $subFieldsRaw !== []) {
            $previewSet = array_fill_keys(array_map('strval', $previewColumns), true);
            $out = [];
            foreach ($subFieldsRaw as $c) {
                $c = (string) $c;
                if ($c !== '' && isset($previewSet[$c])) {
                    $out[] = $c;
                }
            }

            return $out;
        }

        $headerRows = $layout['header_rows'] ?? $layout['headerRows'] ?? null;
        if (! is_array($headerRows) || count($headerRows) < 2) {
            return [];
        }

        $h0 = is_array($headerRows[0] ?? null) ? $headerRows[0] : [];
        $h1 = is_array($headerRows[count($headerRows) - 1] ?? null) ? $headerRows[count($headerRows) - 1] : [];
        $rowspanRaw = $layout['rowspan_columns'] ?? $layout['rowspanColumns'] ?? [];
        $rowspanSet = [];
        if (is_array($rowspanRaw)) {
            foreach ($rowspanRaw as $c) {
                $rowspanSet[(string) $c] = true;
            }
        }

        $keysRaw = $layout['column_keys'] ?? $layout['columnKeys'] ?? [];
        $keys = is_array($keysRaw) && $keysRaw !== [] ? array_map('strval', $keysRaw) : $previewColumns;
        $previewSet = array_fill_keys(array_map('strval', $previewColumns), true);
        $displayNames = $layout['column_display_names'] ?? $layout['columnDisplayNames'] ?? [];
        if (! is_array($displayNames)) {
            $displayNames = [];
        }

        $out = [];
        $seen = [];
        $count = max(count($keys), count($h0), count($h1));
        for ($i = 0; $i < $count; $i++) {
            $key = trim((string) ($keys[$i] ?? ''));
            if ($key === '') {
                continue;
            }

            $colName = $key;
            if (! isset($previewSet[$colName])) {
                $display = trim((string) ($displayNames[$key] ?? ''));
                if ($display !== '' && isset($previewSet[$display])) {
                    $colName = $display;
                } else {
                    continue;
                }
            }

            if (isset($rowspanSet[$key]) || isset($rowspanSet[$colName])) {
                continue;
            }

            $sub = trim((string) ($h1[$i] ?? ($displayNames[$key] ?? '')));
            $top = trim((string) ($h0[$i] ?? ''));
            if ($sub !== '' && $sub !== $top) {
                if (! isset($seen[$colName])) {
                    $out[] = $colName;
                    $seen[$colName] = true;
                }
                continue;
            }
            if (isset($displayNames[$key]) && ! isset($seen[$colName])) {
                $out[] = $colName;
                $seen[$colName] = true;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>|null  $layout
     * @param  list<string>  $selectedColumns
     * @param  list<string>  $previewColumns
     */
    public function shouldUseSubtableRowJoin(?array $layout, array $selectedColumns, array $previewColumns): bool
    {
        $subLabels = $this->resolveSubtableColumnLabels($layout, $previewColumns);
        if ($subLabels === []) {
            return false;
        }
        $selected = array_fill_keys(array_map('strval', $selectedColumns), true);

        foreach ($subLabels as $label) {
            if (isset($selected[$label])) {
                return true;
            }
        }

        return false;
    }

    /**
     * layout 是否包含主子表结构（扁平行表返回 false，不做主表折叠）。
     *
     * @param  array<string, mixed>|null  $layout
     * @param  list<string>  $previewColumns
     */
    public function layoutHasSubtableStructure(?array $layout, array $previewColumns): bool
    {
        if ($layout === null) {
            return false;
        }

        $subFieldsRaw = $layout['sub_fields'] ?? $layout['subFields'] ?? null;
        if (is_array($subFieldsRaw) && $subFieldsRaw !== []) {
            return true;
        }

        return $this->resolveSubtableColumnLabels($layout, $previewColumns) !== [];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $columns
     * @param  array<string, mixed>|null  $layout
     * @return list<array<string, mixed>>
     */
    public function collapseRowsToMainTable(array $rows, array $columns, ?array $layout): array
    {
        if (count($rows) <= 1) {
            return $rows;
        }

        $groupCols = [];
        $rowspanRaw = $layout['rowspan_columns'] ?? $layout['rowspanColumns'] ?? null;
        if (is_array($rowspanRaw)) {
            foreach ($rowspanRaw as $c) {
                $c = (string) $c;
                if (in_array($c, $columns, true)) {
                    $groupCols[] = $c;
                }
            }
        }
        if ($groupCols === []) {
            $groupCols = $this->inferFallbackRowspanColumns($rows, $columns);
        }
        if ($groupCols === []) {
            return $rows;
        }

        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            $key = $this->rowGroupKey($row, $groupCols);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $row;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function inferFallbackRowspanColumns(array $rows, array $columns): array
    {
        $out = [];
        $maxProbe = min(5, count($columns));
        for ($i = 0; $i < $maxProbe; $i++) {
            $col = $columns[$i];
            $repeats = false;
            for ($r = 1, $n = count($rows); $r < $n; $r++) {
                $cur = trim((string) ($rows[$r][$col] ?? ''));
                $prev = trim((string) ($rows[$r - 1][$col] ?? ''));
                if ($cur !== '' && $cur === $prev) {
                    $repeats = true;
                    break;
                }
            }
            if ($repeats) {
                $out[] = $col;
            } elseif ($out !== []) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $cols
     */
    private function rowGroupKey(array $row, array $cols): string
    {
        $parts = [];
        foreach ($cols as $c) {
            $parts[] = (string) ($row[$c] ?? '');
        }

        return implode("\0", $parts);
    }
}
