<?php

namespace App\Insight\Access;

/**
 * 在 ai-service 进程内对一批实例做分组聚合。
 *
 * 用于「提问者只能看部分数据」的场景：forms 内部聚合接口没有 created_by 过滤，
 * 只能走带 X-Form-* 头的公共 instances/query 把可见行拉下来（≤ 5000 行），再在这里算。
 * 输出与 /internal/forms/dashboard-query/aggregate 同形：{categories, periods, series, totals, comparison}。
 *
 * 支持：≤2 个维度（日期维度按 dateGranularity 分桶）、sum/avg/count/distinct_count/min/max、sort、limit。
 * 不支持：环比 / 同比（comparison.mode 只回 none），需要时由工具层算两次再比。
 */
final class LocalAggregator
{
    public const MAX_ROWS = 5000;

    /**
     * @param  list<array<string, mixed>>  $items  instances/query 返回的 items（含 root_values / status）
     * @param  list<array{fieldId: string, dateGranularity?: string}>  $dimensions
     * @param  list<array{fieldId: string, aggregation: string, name?: string}>  $metrics
     * @param  array<string, string>  $fieldTypes
     * @param  array{field?: string, order?: string}|null  $sort
     * @return array<string, mixed>
     */
    public function aggregate(array $items, array $dimensions, array $metrics, array $fieldTypes = [], ?array $sort = null, int $limit = 200, bool $excludeDrafts = false): array
    {
        $dimensions = array_slice(array_values($dimensions), 0, 2);
        $metrics = array_values($metrics);
        $groups = [];

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            if ($excludeDrafts && (($item['status'] ?? '') === 'draft')) {
                continue;
            }

            $root = is_array($item['root_values'] ?? null) ? $item['root_values'] : [];
            $labels = [];

            foreach ($dimensions as $dimension) {
                $labels[] = $this->bucketLabel($root[$dimension['fieldId']] ?? null, $dimension, $fieldTypes);
            }

            $key = implode("\x1f", $labels);

            if (! isset($groups[$key])) {
                $groups[$key] = ['labels' => $labels, 'acc' => array_fill(0, count($metrics), ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null, 'distinct' => [], 'rows' => 0])];
            }

            foreach ($metrics as $index => $metric) {
                $value = $root[$metric['fieldId']] ?? null;
                $acc = &$groups[$key]['acc'][$index];
                $acc['rows']++;

                if ($metric['aggregation'] === 'count') {
                    $acc['count']++;

                    continue;
                }

                if ($metric['aggregation'] === 'distinct_count') {
                    $scalar = $this->scalarKey($value);
                    if ($scalar !== null) {
                        $acc['distinct'][$scalar] = true;
                    }

                    continue;
                }

                $number = $this->toNumber($value);
                if ($number === null) {
                    continue;
                }
                $acc['sum'] += $number;
                $acc['count']++;
                $acc['min'] = $acc['min'] === null ? $number : min($acc['min'], $number);
                $acc['max'] = $acc['max'] === null ? $number : max($acc['max'], $number);
                unset($acc);
            }
        }

        $rows = [];
        foreach ($groups as $group) {
            $values = [];
            foreach ($metrics as $index => $metric) {
                $values[] = $this->finish($group['acc'][$index], $metric['aggregation']);
            }
            $rows[] = ['label' => implode(' / ', array_map(static fn (string $l): string => $l === '' ? '未分类' : $l, $group['labels'])), 'values' => $values];
        }

        $this->sortRows($rows, $metrics, $dimensions, $sort);

        if ($limit > 0) {
            $rows = array_slice($rows, 0, $limit);
        }

        // totals 按全部可见行算（不受 limit 影响），与服务端语义一致
        $totals = [];
        foreach ($metrics as $index => $metric) {
            $all = ['sum' => 0.0, 'count' => 0, 'min' => null, 'max' => null, 'distinct' => [], 'rows' => 0];
            foreach ($groups as $group) {
                $acc = $group['acc'][$index];
                $all['sum'] += $acc['sum'];
                $all['count'] += $acc['count'];
                $all['rows'] += $acc['rows'];
                $all['min'] = $acc['min'] === null ? $all['min'] : ($all['min'] === null ? $acc['min'] : min($all['min'], $acc['min']));
                $all['max'] = $acc['max'] === null ? $all['max'] : ($all['max'] === null ? $acc['max'] : max($all['max'], $acc['max']));
                $all['distinct'] += $acc['distinct'];
            }
            // 同一字段多种聚合时保留第一个（服务端按 fieldId 键控，也只有一个槽位）
            $totals[$metric['fieldId']] ??= $this->finish($all, $metric['aggregation']);
        }

        $series = [];
        foreach ($metrics as $index => $metric) {
            $series[] = [
                'fieldId' => $metric['fieldId'],
                'name' => (string) (($metric['name'] ?? '') !== '' ? $metric['name'] : $metric['fieldId']),
                'aggregation' => $metric['aggregation'],
                'values' => array_map(static fn (array $r) => $r['values'][$index], $rows),
            ];
        }

        return [
            'categories' => array_map(static fn (array $r): string => $r['label'], $rows),
            'periods' => [],
            'series' => $series,
            'totals' => $totals,
            'comparison' => ['mode' => 'none', 'time_field' => '', 'granularity' => '', 'display' => ''],
        ];
    }

    /**
     * 字段去重值（与 /field-distinct 同形：{fieldId: [values]}）。
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $fieldIds
     * @return array<string, list<string>>
     */
    public function distinct(array $items, array $fieldIds, int $limitPerField = 200): array
    {
        $out = [];
        foreach ($fieldIds as $fieldId) {
            $seen = [];
            foreach ($items as $item) {
                $value = $item['root_values'][$fieldId] ?? null;
                foreach ($this->flatten($value) as $v) {
                    if ($v !== '' && ! isset($seen[$v])) {
                        $seen[$v] = true;
                    }
                    if (count($seen) >= $limitPerField) {
                        break 2;
                    }
                }
            }
            $out[$fieldId] = array_keys($seen);
        }

        return $out;
    }

    /** @param  array<string, string>  $fieldTypes */
    private function bucketLabel(mixed $value, array $dimension, array $fieldTypes): string
    {
        $type = $fieldTypes[$dimension['fieldId']] ?? '';
        $granularity = (string) ($dimension['dateGranularity'] ?? '');

        if ($granularity !== '' || in_array($type, ['date', 'datetime', 'date_time'], true)) {
            $ts = $this->toTimestamp($value);
            if ($ts === null) {
                return '';
            }
            $dt = (new \DateTimeImmutable('@'.$ts))->setTimezone(new \DateTimeZone('Asia/Shanghai'));

            return match ($granularity) {
                'year' => $dt->format('Y'),
                'year_quarter' => $dt->format('Y').'-Q'.(string) intdiv((int) $dt->format('n') + 2, 3),
                'year_week' => $dt->format('o').'-W'.$dt->format('W'),
                'year_month_day' => $dt->format('Y-m-d'),
                default => $dt->format('Y-m'),
            };
        }

        $flat = $this->flatten($value);

        return implode('、', $flat);
    }

    /** @return list<string> */
    private function flatten(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (is_array($value)) {
            // 选项 / 成员 / 关联数据等：取 label/name/value 之类的可读项
            if (array_is_list($value)) {
                $out = [];
                foreach ($value as $v) {
                    foreach ($this->flatten($v) as $s) {
                        $out[] = $s;
                    }
                }

                return $out;
            }
            foreach (['label', 'name', 'title', 'text', 'value', 'id'] as $k) {
                if (isset($value[$k]) && is_scalar($value[$k])) {
                    return [trim((string) $value[$k])];
                }
            }

            return [];
        }
        if (is_bool($value)) {
            return [$value ? '是' : '否'];
        }

        $s = trim((string) $value);

        return $s === '' ? [] : [$s];
    }

    private function scalarKey(mixed $value): ?string
    {
        $flat = $this->flatten($value);

        return $flat === [] ? null : implode('|', $flat);
    }

    private function toNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value)) {
            $s = str_replace([',', '，', ' '], '', trim($value));
            if ($s === '') {
                return null;
            }
            if (str_ends_with($s, '%')) {
                $s = substr($s, 0, -1);
            }

            return is_numeric($s) ? (float) $s : null;
        }
        if (is_array($value) && isset($value['value'])) {
            return $this->toNumber($value['value']);
        }

        return null;
    }

    private function toTimestamp(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            $n = (int) $value;

            return $n > 10_000_000_000 ? intdiv($n, 1000) : $n;
        }
        if (is_array($value)) {
            $value = $value['value'] ?? $value[0] ?? null;

            return $this->toTimestamp($value);
        }
        if (! is_string($value)) {
            return null;
        }
        $s = trim($value);
        if (ctype_digit($s)) {
            return $this->toTimestamp((int) $s);
        }
        try {
            return (new \DateTimeImmutable($s, new \DateTimeZone('Asia/Shanghai')))->getTimestamp();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @param  array{sum: float, count: int, min: ?float, max: ?float, distinct: array<string, true>, rows: int}  $acc */
    private function finish(array $acc, string $aggregation): float|int
    {
        $value = match ($aggregation) {
            'count' => $acc['count'],
            'distinct_count' => count($acc['distinct']),
            'avg' => $acc['count'] > 0 ? $acc['sum'] / $acc['count'] : 0,
            'min' => $acc['min'] ?? 0,
            'max' => $acc['max'] ?? 0,
            default => $acc['sum'],
        };

        if (is_float($value)) {
            $rounded = round($value, 4);

            return floor($rounded) == $rounded && abs($rounded) < PHP_INT_MAX ? (int) $rounded : $rounded;
        }

        return $value;
    }

    /**
     * @param  list<array{label: string, values: list<float|int>}>  $rows
     * @param  list<array{fieldId: string, aggregation: string}>  $metrics
     * @param  list<array{fieldId: string}>  $dimensions
     */
    private function sortRows(array &$rows, array $metrics, array $dimensions, ?array $sort): void
    {
        $field = (string) ($sort['field'] ?? '');
        $desc = (($sort['order'] ?? 'asc') === 'desc');

        $metricIndex = null;
        foreach ($metrics as $i => $m) {
            if ($m['fieldId'] === $field) {
                $metricIndex = $i;
                break;
            }
        }

        if ($metricIndex !== null) {
            usort($rows, static fn (array $a, array $b): int => $desc
                ? $b['values'][$metricIndex] <=> $a['values'][$metricIndex]
                : $a['values'][$metricIndex] <=> $b['values'][$metricIndex]);

            return;
        }

        // 默认按分组标签升序（日期桶因此天然按时间排）
        usort($rows, static fn (array $a, array $b): int => $desc
            ? strnatcmp($b['label'], $a['label'])
            : strnatcmp($a['label'], $b['label']));
    }
}
