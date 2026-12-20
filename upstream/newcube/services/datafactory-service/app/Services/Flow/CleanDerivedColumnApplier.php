<?php

namespace App\Services\Flow;

/**
 * 列设置派生列：排名、累加汇总（需全表扫描，在逐行公式之后执行）。
 */
final class CleanDerivedColumnApplier
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $formulaFields  归一化后的 formula_fields
     */
    public function apply(array &$rows, array $formulaFields): void
    {
        foreach ($formulaFields as $ff) {
            if (! is_array($ff)) {
                continue;
            }
            $kind = strtolower(trim((string) ($ff['calc_kind'] ?? $ff['calcKind'] ?? 'formula')));
            if ($kind !== 'rank' && $kind !== 'cumulative') {
                continue;
            }
            $src = trim((string) ($ff['source_field'] ?? $ff['sourceField'] ?? $ff['expression'] ?? ''));
            $outCol = trim((string) ($ff['name'] ?? ''));
            if ($src === '' || $outCol === '') {
                continue;
            }
            if ($kind === 'rank') {
                $this->applyRank($rows, $src, $outCol);
            } else {
                $this->applyCumulative($rows, $src, $outCol);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function applyRank(array &$rows, string $src, string $outCol): void
    {
        $indexed = [];
        foreach ($rows as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            $indexed[] = ['i' => $i, 'v' => $this->cellVal($row, $src)];
        }
        usort($indexed, function (array $a, array $b): int {
            return $this->compareForRank($a['v'], $b['v']);
        });
        $rank = 0;
        $pos = 0;
        $prev = new \stdClass;
        foreach ($indexed as $item) {
            $pos++;
            if ($item['v'] !== $prev) {
                $rank = $pos;
                $prev = $item['v'];
            }
            $rows[$item['i']][$outCol] = $rank;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function applyCumulative(array &$rows, string $src, string $outCol): void
    {
        $sum = 0.0;
        foreach ($rows as &$row) {
            if (! is_array($row)) {
                continue;
            }
            $sum += $this->toNumber($this->cellVal($row, $src));
            $row[$outCol] = $sum;
        }
        unset($row);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function cellVal(array $row, string $key): mixed
    {
        $key = trim($key);
        if ($key === '') {
            return null;
        }
        if (array_key_exists($key, $row)) {
            return $row[$key];
        }
        foreach ($row as $k => $v) {
            if (trim((string) $k) === $key) {
                return $v;
            }
        }

        return null;
    }

    private function compareForRank(mixed $a, mixed $b): int
    {
        $na = $this->toNumberOrNull($a);
        $nb = $this->toNumberOrNull($b);
        if ($na !== null && $nb !== null) {
            return $na <=> $nb;
        }

        return strcmp((string) ($a ?? ''), (string) ($b ?? ''));
    }

    private function toNumberOrNull(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) {
            return (float) $v;
        }
        if (is_string($v) && is_numeric(trim($v))) {
            return (float) trim($v);
        }

        return null;
    }

    private function toNumber(mixed $v): float
    {
        $n = $this->toNumberOrNull($v);

        return $n ?? 0.0;
    }
}
