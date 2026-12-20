<?php

namespace App\Services\Flow;

/**
 * 在内存中对预览行做 GROUP BY + 聚合，与 {@see AggregateNodeExecutor} 语义对齐（列键为业务 field_name / 别名）。
 */
final class AggregateResultBuilder
{
    /**
     * @param  list<array<string, mixed>>  $upstreamRows
     * @param  list<array{field_code: string, field_name: string, field_type: string, sort_order: int}>  $groups
     * @param  list<array{field_code: string, field_name: string, field_type: string, aggregate_func: string, alias_code: string, alias_name: string, sort_order: int}>  $metrics
     * @return array{columns: list<string>, rows: list<array<string, mixed>>}
     */
    public function build(array $upstreamRows, array $groups, array $metrics): array
    {
        if ($groups === [] && $metrics === []) {
            return ['columns' => [], 'rows' => []];
        }

        $buckets = [];
        foreach ($upstreamRows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $gk = $this->bucketKey($row, $groups);
            if (! isset($buckets[$gk])) {
                $buckets[$gk] = [];
            }
            $buckets[$gk][] = $row;
        }

        $outCols = [];
        foreach ($groups as $g) {
            $outCols[] = (string) $g['field_name'];
        }
        foreach ($metrics as $m) {
            $outCols[] = (string) $m['alias_name'];
        }

        $outRows = [];
        foreach ($buckets as $bucketRows) {
            $line = [];
            foreach ($groups as $g) {
                $first = $bucketRows[0] ?? [];
                $line[(string) $g['field_name']] = $this->groupDisplayValue($first, $g);
            }
            foreach ($metrics as $m) {
                $line[(string) $m['alias_name']] = $this->reduceMetric($bucketRows, $m);
            }
            $outRows[] = $line;
        }

        return ['columns' => $outCols, 'rows' => $outRows];
    }

    /**
     * @param  list<array<string, mixed>>  $bucketRows
     * @param  array{field_code: string, field_name: string, field_type: string, aggregate_func: string, alias_code: string, alias_name: string, sort_order: int}  $m
     */
    private function reduceMetric(array $bucketRows, array $m): mixed
    {
        $name = (string) $m['field_name'];
        $code = (string) $m['field_code'];
        $fn = strtolower((string) $m['aggregate_func']);

        return match ($fn) {
            'sum' => $this->aggSum($bucketRows, $name, $code),
            'avg' => $this->aggAvg($bucketRows, $name, $code),
            'max' => $this->aggMax($bucketRows, $name, $code),
            'min' => $this->aggMin($bucketRows, $name, $code),
            'count_distinct' => $this->aggCountDistinct($bucketRows, $name, $code),
            'var_samp' => $this->aggVarSamp($bucketRows, $name, $code),
            'stddev_samp' => $this->aggStddevSamp($bucketRows, $name, $code),
            'median' => $this->aggMedian($bucketRows, $name, $code),
            'count' => $this->aggCount($bucketRows, $name, $code),
            default => $this->aggCount($bucketRows, $name, $code),
        };
    }

    /**
     * @param  list<array<string, mixed>>  $bucketRows
     */
    private function aggCount(array $bucketRows, string $fieldName, string $fieldCode): int
    {
        $n = 0;
        foreach ($bucketRows as $r) {
            $v = $this->cell($r, $fieldName, $fieldCode);
            if ($v !== null) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * @param  list<array<string, mixed>>  $bucketRows
     */
    private function aggCountDistinct(array $bucketRows, string $fieldName, string $fieldCode): int
    {
        $set = [];
        foreach ($bucketRows as $r) {
            $v = $this->cell($r, $fieldName, $fieldCode);
            if ($v === null) {
                continue;
            }
            $set[(string) $v] = true;
        }

        return count($set);
    }

    /**
     * @param  list<array<string, mixed>>  $bucketRows
     */
    private function aggSum(array $bucketRows, string $fieldName, string $fieldCode): float
    {
        $s = 0.0;
        foreach ($bucketRows as $r) {
            $v = $this->cell($r, $fieldName, $fieldCode);
            if ($this->isAggNumeric($v)) {
                $s += $this->toFloat($v);
            }
        }

        return $s;
    }

    /**
     * @param  list<array<string, mixed>>  $bucketRows
     */
    private function aggAvg(array $bucketRows, string $fieldName, string $fieldCode): ?float
    {
        $s = 0.0;
        $c = 0;
        foreach ($bucketRows as $r) {
            $v = $this->cell($r, $fieldName, $fieldCode);
            if ($this->isAggNumeric($v)) {
                $s += $this->toFloat($v);
                $c++;
            }
        }

        return $c > 0 ? $s / $c : null;
    }

    /**
     * @param  list<array<string, mixed>>  $bucketRows
     * @return  list<float>
     */
    private function aggNumericValues(array $bucketRows, string $fieldName, string $fieldCode): array
    {
        $xs = [];
        foreach ($bucketRows as $r) {
            $v = $this->cell($r, $fieldName, $fieldCode);
            if ($this->isAggNumeric($v)) {
                $xs[] = $this->toFloat($v);
            }
        }

        return $xs;
    }

    /**
     * 样本方差（n&lt;2 时为 null），与 MySQL VAR_SAMP 一致。
     *
     * @param  list<array<string, mixed>>  $bucketRows
     */
    private function aggVarSamp(array $bucketRows, string $fieldName, string $fieldCode): ?float
    {
        $xs = $this->aggNumericValues($bucketRows, $fieldName, $fieldCode);
        $n = count($xs);
        if ($n < 2) {
            return null;
        }
        $mean = array_sum($xs) / $n;
        $s = 0.0;
        foreach ($xs as $x) {
            $d = $x - $mean;
            $s += $d * $d;
        }

        return $s / ($n - 1);
    }

    /**
     * 样本标准差（STDDEV_SAMP）。
     *
     * @param  list<array<string, mixed>>  $bucketRows
     */
    private function aggStddevSamp(array $bucketRows, string $fieldName, string $fieldCode): ?float
    {
        $v = $this->aggVarSamp($bucketRows, $fieldName, $fieldCode);
        if ($v === null) {
            return null;
        }

        return sqrt($v);
    }

    /**
     * 中位数：对可解析为数值的样本排序后取中位（偶数个取中间两数平均）。
     *
     * @param  list<array<string, mixed>>  $bucketRows
     */
    private function aggMedian(array $bucketRows, string $fieldName, string $fieldCode): ?float
    {
        $xs = $this->aggNumericValues($bucketRows, $fieldName, $fieldCode);
        $n = count($xs);
        if ($n === 0) {
            return null;
        }
        sort($xs, SORT_NUMERIC);
        if ($n % 2 === 1) {
            return $xs[intdiv($n, 2)];
        }

        return ($xs[$n / 2 - 1] + $xs[$n / 2]) / 2.0;
    }

    private function isAggNumeric(mixed $v): bool
    {
        if (is_int($v)) {
            return true;
        }
        if (is_float($v)) {
            return ! is_nan($v);
        }
        if (is_string($v)) {
            $t = trim($v);
            if ($t === '' || strcasecmp($t, 'null') === 0) {
                return false;
            }

            return is_numeric($t);
        }

        return false;
    }

    private function toFloat(mixed $v): float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (is_string($v)) {
            return (float) trim($v);
        }

        return 0.0;
    }

    /**
     * @param  list<array<string, mixed>>  $bucketRows
     */
    private function aggMax(array $bucketRows, string $fieldName, string $fieldCode): mixed
    {
        $best = null;
        foreach ($bucketRows as $r) {
            $v = $this->cell($r, $fieldName, $fieldCode);
            if ($v === null) {
                continue;
            }
            if ($best === null || $this->cmp($v, $best) > 0) {
                $best = $v;
            }
        }

        return $best;
    }

    /**
     * @param  list<array<string, mixed>>  $bucketRows
     */
    private function aggMin(array $bucketRows, string $fieldName, string $fieldCode): mixed
    {
        $best = null;
        foreach ($bucketRows as $r) {
            $v = $this->cell($r, $fieldName, $fieldCode);
            if ($v === null) {
                continue;
            }
            if ($best === null || $this->cmp($v, $best) < 0) {
                $best = $v;
            }
        }

        return $best;
    }

    private function cmp(mixed $a, mixed $b): int
    {
        if (is_numeric($a) && is_numeric($b)) {
            $fa = (float) $a;
            $fb = (float) $b;

            return $fa <=> $fb;
        }

        return strcmp((string) $a, (string) $b);
    }

    /**
     * @param  array{field_code: string, field_name: string, field_type: string, sort_order: int, group_mode?: ?string}  $g
     */
    private function groupDisplayValue(array $row, array $g): mixed
    {
        $raw = $this->cell($row, (string) $g['field_name'], (string) $g['field_code']);
        $mode = AggregateDateGroupMode::normalizeMode($g['group_mode'] ?? null, (string) ($g['field_type'] ?? 'string'));
        if ($mode !== null && AggregateDateGroupMode::isDateTimeFieldType((string) ($g['field_type'] ?? ''))) {
            $formatted = AggregateDateGroupMode::formatValue($raw, $mode);

            return $formatted ?? $raw;
        }

        return $raw;
    }

    /**
     * @param  list<array{field_code: string, field_name: string, field_type: string, sort_order: int, group_mode?: ?string}>  $groups
     */
    private function bucketKey(array $row, array $groups): string
    {
        $parts = [];
        foreach ($groups as $g) {
            $parts[] = json_encode($this->groupDisplayValue($row, $g), JSON_UNESCAPED_UNICODE);
        }

        return implode("\x1e", $parts);
    }

    private function cell(array $row, string $fieldName, string $fieldCode): mixed
    {
        foreach ([$fieldName, $fieldCode] as $k) {
            $k = trim($k);
            if ($k !== '' && array_key_exists($k, $row)) {
                return $row[$k];
            }
        }
        foreach (array_keys($row) as $rk) {
            if (trim((string) $rk) === trim($fieldName)) {
                return $row[$rk];
            }
        }

        return null;
    }
}
