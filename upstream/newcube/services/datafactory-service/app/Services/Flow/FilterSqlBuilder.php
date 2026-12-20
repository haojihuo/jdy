<?php

namespace App\Services\Flow;

/**
 * 将嵌套筛选树编译为 SQL WHERE 子句中的布尔表达式（不含 WHERE 关键字）。
 *
 * 用于发布物化或调试预览时拼接 SQL；字符串按 MySQL 风格单引号转义。
 * 列名使用反引号包裹。
 */
final class FilterSqlBuilder
{
    /**
     * @param  array{logic?: string, children?: list<mixed>}  $filters  归一化后的树根 { logic, children }
     */
    public function build(array $filters): string
    {
        $children = $filters['children'] ?? [];
        if (! is_array($children) || $children === []) {
            return '1=1';
        }
        $logic = strtoupper(trim((string) ($filters['logic'] ?? 'AND')));
        if ($logic !== 'OR') {
            $logic = 'AND';
        }
        $parts = [];
        foreach ($children as $ch) {
            if (! is_array($ch)) {
                continue;
            }
            $sql = $this->buildNode($ch);
            if ($sql !== '') {
                $parts[] = $sql;
            }
        }
        if ($parts === []) {
            return '1=1';
        }
        if (count($parts) === 1) {
            return $parts[0];
        }

        return '('.implode(' '.$logic.' ', $parts).')';
    }

    /**
     * @param  array<string, mixed>  $node
     */
    private function buildNode(array $node): string
    {
        $t = strtolower(trim((string) ($node['type'] ?? 'condition')));
        if ($t === 'group') {
            $b = new self;

            return $b->build($node);
        }

        return $this->buildCondition($node);
    }

    /**
     * @param  array<string, mixed>  $c
     */
    private function buildCondition(array $c): string
    {
        $field = trim((string) ($c['field'] ?? ''));
        $opRaw = trim((string) ($c['operator'] ?? ''));
        $valRaw = (string) ($c['value'] ?? '');
        if ($field === '' || $opRaw === '') {
            return '';
        }
        $col = $this->quoteIdentifier($field);
        $op = strtoupper($opRaw);

        return match ($op) {
            '=', '==' => $col.' = '.$this->quoteValue($valRaw),
            '!=', '<>' => $col.' <> '.$this->quoteValue($valRaw),
            '>' => $col.' > '.$this->quoteValue($valRaw),
            '>=' => $col.' >= '.$this->quoteValue($valRaw),
            '<' => $col.' < '.$this->quoteValue($valRaw),
            '<=' => $col.' <= '.$this->quoteValue($valRaw),
            'LIKE' => $col.' LIKE '.$this->quoteValue('%'.$valRaw.'%'),
            'LEFT_LIKE' => $col.' LIKE '.$this->quoteValue('%'.$valRaw),
            'RIGHT_LIKE' => $col.' LIKE '.$this->quoteValue($valRaw.'%'),
            'NOT LIKE' => $col.' NOT LIKE '.$this->quoteValue($valRaw),
            'IN' => $col.' IN '.$this->buildInList($valRaw),
            'NOT IN' => $col.' NOT IN '.$this->buildInList($valRaw),
            'IS NULL' => $col.' IS NULL',
            'IS NOT NULL' => $col.' IS NOT NULL',
            default => '',
        };
    }

    private function quoteIdentifier(string $name): string
    {
        $s = str_replace('`', '``', $name);

        return '`'.$s.'`';
    }

    private function quoteValue(string $s): string
    {
        return "'".str_replace(['\\', "'"], ['\\\\', "''"], $s)."'"; // jdy2-audit: Z-150 escape backslash
    }

    /**
     * IN / NOT IN：支持逗号分隔或 JSON 数组。
     */
    private function buildInList(string $valRaw): string
    {
        $parts = [];
        $dec = json_decode($valRaw, true);
        if (is_array($dec)) {
            foreach ($dec as $x) {
                $parts[] = $this->quoteValue(trim((string) $x));
            }
        } else {
            foreach (preg_split('/\s*,\s*/', $valRaw, -1, PREG_SPLIT_NO_EMPTY) as $x) {
                $parts[] = $this->quoteValue(trim((string) $x));
            }
        }
        if ($parts === []) {
            return "('')";
        }

        return '('.implode(', ', $parts).')';
    }
}
