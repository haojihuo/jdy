<?php

namespace App\Services\Flow;

/**
 * Excel 子表展开：主表字段向下填充（兼容导入时未展开的历史数据）。
 */
final class ExcelSubtableExpandHelper
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $columns
     * @param  array<string, mixed>|null  $layout
     * @return list<array<string, mixed>>
     */
    public function applyIfNeeded(array $rows, array $columns, ?array $layout): array
    {
        if ($rows === [] || $layout === null) {
            return $rows;
        }

        if (! empty($layout['expanded'])) {
            return $rows;
        }

        $mainFields = $this->resolveMainFields($layout, $columns);
        if ($mainFields === []) {
            return $rows;
        }

        return $this->fillDownMainFields($rows, $mainFields);
    }

    /**
     * @param  array<string, mixed>  $layout
     * @param  list<string>  $columns
     * @return list<string>
     */
    private function resolveMainFields(array $layout, array $columns): array
    {
        $colSet = array_fill_keys($columns, true);
        $mainRaw = $layout['main_fields'] ?? $layout['mainFields'] ?? null;
        if (! is_array($mainRaw) || $mainRaw === []) {
            $mainRaw = $layout['rowspan_columns'] ?? $layout['rowspanColumns'] ?? [];
        }

        $out = [];
        if (is_array($mainRaw)) {
            foreach ($mainRaw as $c) {
                $c = (string) $c;
                if ($c !== '' && isset($colSet[$c])) {
                    $out[] = $c;
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $mainFields
     * @return list<array<string, mixed>>
     */
    private function fillDownMainFields(array $rows, array $mainFields): array
    {
        $lastValues = [];
        $out = [];

        foreach ($rows as $row) {
            $line = $row;
            foreach ($mainFields as $field) {
                $val = $line[$field] ?? null;
                if (! $this->isBlank($val)) {
                    $lastValues[$field] = $val;
                } elseif (array_key_exists($field, $lastValues)) {
                    $line[$field] = $lastValues[$field];
                }
            }
            $out[] = $line;
        }

        return $out;
    }

    private function isBlank(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        return trim((string) $value) === '';
    }
}
