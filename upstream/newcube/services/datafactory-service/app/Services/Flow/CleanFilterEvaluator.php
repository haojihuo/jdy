<?php

namespace App\Services\Flow;

/**
 * 清洗节点嵌套条件筛选（内存计算，与预览/物化一致）。
 *
 * 运算符语义尽量贴近 SQL；支持旧版扁平结构经归一化后的 `{ logic, children }` 树。
 */
final class CleanFilterEvaluator
{
    /**
     * @param  array<string, mixed>  $row  上游预览行（列键一般为 field_name / source_column）
     * @param  array{logic?: string, children?: list<mixed>}  $filters
     */
    public function matches(array $row, array $filters): bool
    {
        $children = $filters['children'] ?? null;
        if (! is_array($children) || $children === []) {
            return true;
        }
        $logic = strtoupper((string) ($filters['logic'] ?? 'AND'));
        if ($logic !== 'OR') {
            $logic = 'AND';
        }

        return $this->evalChildren($row, $logic, $children);
    }

    /**
     * @param  list<mixed>  $children
     */
    private function evalChildren(array $row, string $logic, array $children): bool
    {
        $results = [];
        foreach ($children as $ch) {
            if (! is_array($ch)) {
                continue;
            }
            $t = strtolower(trim((string) ($ch['type'] ?? 'condition')));
            if ($t === 'group') {
                $gLogic = strtoupper((string) ($ch['logic'] ?? 'AND'));
                if ($gLogic !== 'OR') {
                    $gLogic = 'AND';
                }
                $nested = $ch['children'] ?? [];
                $results[] = is_array($nested)
                    ? $this->evalChildren($row, $gLogic, $nested)
                    : true;
            } else {
                $results[] = $this->oneCondition($row, $ch);
            }
        }
        if ($results === []) {
            return true;
        }
        if ($logic === 'OR') {
            foreach ($results as $r) {
                if ($r) {
                    return true;
                }
            }

            return false;
        }
        foreach ($results as $r) {
            if (! $r) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $c
     */
    private function oneCondition(array $row, array $c): bool
    {
        $field = trim((string) ($c['field'] ?? ''));
        $op = strtoupper(trim((string) ($c['operator'] ?? '')));
        $valRaw = (string) ($c['value'] ?? '');

        if ($field === '' || $op === '') {
            return true;
        }

        $cell = $this->cell($row, $field);

        return match ($op) {
            '=', '==' => $this->cmpEq($cell, $valRaw),
            '!=' , '<>' => ! $this->cmpEq($cell, $valRaw),
            '>' => $this->cmpNum($cell, $valRaw) > 0,
            '>=' => $this->cmpNum($cell, $valRaw) >= 0,
            '<' => $this->cmpNum($cell, $valRaw) < 0,
            '<=' => $this->cmpNum($cell, $valRaw) <= 0,
            'LIKE' => $this->likePacked($cell, $valRaw, 'contains'),
            'LEFT_LIKE' => $this->likePacked($cell, $valRaw, 'left'),
            'RIGHT_LIKE' => $this->likePacked($cell, $valRaw, 'right'),
            'NOT LIKE' => ! $this->like($cell, $valRaw, false),
            'IN' => $this->inList($cell, $valRaw, false),
            'NOT IN' => ! $this->inList($cell, $valRaw, false),
            'IS NULL' => $cell === null,
            'IS NOT NULL' => $cell !== null,
            default => true,
        };
    }

    private function likePacked(mixed $cell, string $valRaw, string $mode): bool
    {
        $raw = trim($valRaw);
        $pat = match ($mode) {
            'left' => '%'.$raw,
            'right' => $raw.'%',
            default => '%'.$raw.'%',
        };

        return $this->like($cell, $pat, false);
    }

    private function cell(array $row, string $field): mixed
    {
        if (array_key_exists($field, $row)) {
            return $row[$field];
        }
        foreach ($row as $k => $v) {
            if ((string) $k === $field) {
                return $v;
            }
        }

        return null;
    }

    private function cmpEq(mixed $cell, string $valRaw): bool
    {
        if ($cell === null && strtoupper(trim($valRaw)) === 'NULL') {
            return true;
        }
        if ($cell === null) {
            return trim($valRaw) === '';
        }
        if (is_numeric($cell) && is_numeric(trim($valRaw))) {
            return abs(((float) $cell) - ((float) $valRaw)) < 1e-9;
        }

        return trim((string) $cell) === trim($valRaw);
    }

    private function cmpNum(mixed $cell, string $valRaw): int
    {
        $a = $this->toFloat($cell);
        $b = $this->toFloat($valRaw);

        if ($a === null || $b === null) {
            return strcmp((string) $cell, (string) $valRaw);
        }
        if ($a < $b) {
            return -1;
        }
        if ($a > $b) {
            return 1;
        }

        return 0;
    }

    private function toFloat(mixed $v): ?float
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_numeric($v)) {
            return (float) $v;
        }
        $s = trim((string) $v);

        return is_numeric($s) ? (float) $s : null;
    }

    private function like(mixed $cell, string $pattern, bool $_neg): bool
    {
        $s = $cell === null ? '' : (string) $cell;
        $esc = '';
        $len = strlen($pattern);
        for ($i = 0; $i < $len; $i++) {
            $ch = $pattern[$i];
            if ($ch === '\\' && $i + 1 < $len) {
                $esc .= preg_quote($pattern[$i + 1], '#');
                $i++;

                continue;
            }
            if ($ch === '%') {
                $esc .= '.*';

                continue;
            }
            if ($ch === '_') {
                $esc .= '.';

                continue;
            }
            $esc .= preg_quote($ch, '#');
        }

        return (bool) preg_match('#^'.$esc.'$#ui', $s);
    }

    private function inList(mixed $cell, string $valRaw, bool $_neg): bool
    {
        $dec = json_decode($valRaw, true);
        $parts = [];
        if (is_array($dec)) {
            foreach ($dec as $x) {
                $parts[] = trim((string) $x);
            }
        } else {
            foreach (preg_split('/\s*,\s*/', $valRaw, -1, PREG_SPLIT_NO_EMPTY) as $x) {
                $parts[] = trim((string) $x);
            }
        }
        if ($parts === []) {
            return false;
        }
        foreach ($parts as $p) {
            if ($this->cmpEq($cell, $p)) {
                return true;
            }
        }

        return false;
    }
}
