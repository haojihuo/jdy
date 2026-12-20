<?php

namespace App\Services\DataFactory\Executors;

use InvalidArgumentException;

/**
 * 数据工厂「去重」节点（画布类型 dedupe）执行器。
 *
 * 配置存于 {@see \App\Models\DfFlowNode::$config_json} 的 dedupe_fields。
 */
final class DedupeNodeExecutor
{
    /**
     * 对上游 SQL 包一层按去重键保留首行的子查询（MySQL 8+ ROW_NUMBER）。
     *
     * @param  array<string, mixed>  $nodeConfig
     */
    public function buildSql(array $nodeConfig, string $upstreamSql): string
    {
        $upstreamSql = trim($upstreamSql);
        if ($upstreamSql === '') {
            throw new InvalidArgumentException('upstreamSql 不能为空');
        }
        $fields = $this->normalizeFieldCodes($nodeConfig);
        if ($fields === []) {
            throw new InvalidArgumentException('去重字段不能为空');
        }
        $partition = implode(', ', array_map(fn ($f) => $this->quoteIdent($f), $fields));
        $inner = 'SELECT * FROM ('.$upstreamSql.') AS '.$this->quoteIdent('t');
        $numbered = 'SELECT *, ROW_NUMBER() OVER (PARTITION BY '.$partition.' ORDER BY 1) AS '.$this->quoteIdent('_rn').' FROM ('.$inner.') AS '.$this->quoteIdent('u');

        return 'SELECT * FROM ('.$numbered.') AS '.$this->quoteIdent('d').' WHERE '.$this->quoteIdent('_rn').' = 1';
    }

    /**
     * 在内存中对上游预览形状应用去重（列顺序与上游一致）。
     *
     * @param  array{columns: list<string>, rows: list<array<string, mixed>>}  $shape
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    public function applyToShape(array $shape, array $nodeConfig): array
    {
        $cols = $shape['columns'] ?? [];
        $rows = $shape['rows'] ?? [];
        if (! is_array($cols) || ! is_array($rows)) {
            return ['columns' => [], 'rows' => []];
        }
        $fields = $this->normalizeFieldCodes($nodeConfig);
        if ($fields === []) {
            return ['columns' => array_values($cols), 'rows' => array_values($rows)];
        }
        $seen = [];
        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $key = $this->compositeKey($row, $fields);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $row;
        }

        return ['columns' => array_values($cols), 'rows' => $out];
    }

    /**
     * @return list<string>
     */
    private function normalizeFieldCodes(array $nodeConfig): array
    {
        $raw = $nodeConfig['dedupe_fields'] ?? $nodeConfig['dedupeFields'] ?? [];
        $codes = [];
        if (! is_array($raw)) {
            return [];
        }
        foreach ($raw as $row) {
            if (is_string($row)) {
                $fc = trim($row);
            } elseif (is_array($row)) {
                $fc = trim((string) ($row['fieldCode'] ?? $row['field_code'] ?? ''));
            } else {
                continue;
            }
            if ($fc === '') {
                continue;
            }
            $codes[] = $fc;
        }

        return $codes;
    }

    /**
     * @param  list<string>  $fieldCodes
     */
    private function compositeKey(array $row, array $fieldCodes): string
    {
        $parts = [];
        foreach ($fieldCodes as $fc) {
            $v = array_key_exists($fc, $row) ? $row[$fc] : null;
            $parts[] = $v === null ? '' : (string) $v;
        }

        return implode("\u{001E}", $parts);
    }

    private function quoteIdent(string $name): string
    {
        $name = str_replace('`', '``', $name);

        return '`'.$name.'`';
    }
}
