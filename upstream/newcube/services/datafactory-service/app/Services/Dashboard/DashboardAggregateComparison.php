<?php

namespace App\Services\Dashboard;

/**
 * 仪表盘同比/环比：先按时间桶汇总，再拿对比期汇总值算变化率。
 * 旧配置 yoy_mom 一律视为 none，不猜测同比或环比。
 */
final class DashboardAggregateComparison
{
    public const MODE_NONE = 'none';

    public const MODE_MOM = 'mom';

    public const MODE_YOY = 'yoy';

    /** @var list<string> */
    public const GRANULARITIES = ['year', 'year_quarter', 'year_month', 'year_week', 'year_month_day'];

    /**
     * @param  array<string, mixed>  $raw
     * @return array{mode: string, time_field: string, granularity: string, display: string}
     */
    public static function normalize(array $raw): array
    {
        $mode = isset($raw['mode']) && is_string($raw['mode']) ? trim($raw['mode']) : self::MODE_NONE;
        if ($mode === 'yoy_mom') {
            $mode = self::MODE_NONE;
        }
        if (! in_array($mode, [self::MODE_MOM, self::MODE_YOY], true)) {
            $mode = self::MODE_NONE;
        }
        $timeField = '';
        foreach (['time_field', 'timeField'] as $key) {
            if (isset($raw[$key]) && is_string($raw[$key]) && trim($raw[$key]) !== '') {
                $timeField = trim($raw[$key]);
                break;
            }
        }
        $granularity = isset($raw['granularity']) && is_string($raw['granularity'])
            ? trim($raw['granularity'])
            : 'year_month';
        if (! in_array($granularity, self::GRANULARITIES, true)) {
            $granularity = 'year_month';
        }
        $display = isset($raw['display']) && is_string($raw['display']) ? trim($raw['display']) : 'series';
        if ($display !== 'latest') {
            $display = 'series';
        }
        if ($mode !== self::MODE_NONE && $timeField === '') {
            $mode = self::MODE_NONE;
        }

        return [
            'mode' => $mode,
            'time_field' => $timeField,
            'granularity' => $granularity,
            'display' => $display,
        ];
    }

    public static function isActive(array $comparison): bool
    {
        return ($comparison['mode'] ?? self::MODE_NONE) === self::MODE_MOM
            || ($comparison['mode'] ?? self::MODE_NONE) === self::MODE_YOY;
    }

    /**
     * 把对比时间字段上的筛选窗口向前扩一档（环比）或扩到去年同期起点（同比）。
     *
     * @param  list<array<string, mixed>>  $filters
     * @return list<array<string, mixed>>
     */
    public static function expandFilters(
        array $filters,
        string $fieldKey,
        string $timeField,
        string $mode,
        string $granularity
    ): array {
        if (! self::isActive(['mode' => $mode, 'time_field' => $timeField])) {
            return $filters;
        }
        $bounds = self::resolveTimeBounds($filters, $fieldKey, $timeField);
        if ($bounds['start'] === null) {
            return $filters;
        }
        $expandedStart = self::shiftDate($bounds['start'], $mode, $granularity);
        if ($expandedStart === null) {
            return $filters;
        }
        $kept = [];
        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            $code = isset($filter[$fieldKey]) && is_string($filter[$fieldKey]) ? trim($filter[$fieldKey]) : '';
            if ($code === $timeField) {
                continue;
            }
            $kept[] = $filter;
        }
        $endValue = $bounds['end'] !== null
            ? $bounds['end']->modify('-1 day')->format('Y-m-d')
            : '';
        $kept[] = [
            $fieldKey => $timeField,
            'operator' => 'between',
            'value' => [$expandedStart->format('Y-m-d'), $endValue],
        ];

        return $kept;
    }

    /**
     * 只放宽过滤组里对比时间字段的窗口，保留组内匹配方式和其他条件。
     *
     * @param  array<string, mixed>|null  $group
     * @return array<string, mixed>|null
     */
    public static function expandFilterGroup(
        ?array $group,
        string $fieldKey,
        string $timeField,
        string $mode,
        string $granularity
    ): ?array {
        if ($group === null) {
            return null;
        }
        $filters = is_array($group['filters'] ?? null) ? array_values($group['filters']) : [];
        $expanded = self::expandFilters($filters, $fieldKey, $timeField, $mode, $granularity);
        if ($expanded === $filters) {
            return $group;
        }
        $next = $group;
        $next['filters'] = $expanded;

        return $next;
    }

    /**
     * @param  list<array{label: string, base: string, period_key: string, values: list<float|int>}>  $displayRows
     * @param  list<array{label: string, base: string, period_key: string, values: list<float|int>}>  $lookupRows
     * @param  list<array{field_code?: string, fieldId?: string, aggregation: string, name: string}>  $metrics
     * @return array{
     *   categories: list<string>,
     *   periods: list<array{key: string, label: string, period_start: string}>,
     *   series: list<array{fieldId: string, name: string, aggregation: string, values: list<float|int|null>, rawValues: list<float|int|null>, compareValues: list<float|int|null>, changePercents: list<float|null>}>,
     * }
     */
    public static function finish(
        array $displayRows,
        array $lookupRows,
        array $metrics,
        array $comparison,
        string $sort,
        int $limit
    ): array {
        $mode = $comparison['mode'] ?? self::MODE_NONE;
        $granularity = $comparison['granularity'] ?? 'year_month';
        $display = $comparison['display'] ?? 'series';
        $lookup = [];
        foreach ($lookupRows as $row) {
            $lookup[self::rowKey($row['base'] ?? '', $row['period_key'] ?? '')] = $row;
        }

        $joined = [];
        foreach ($displayRows as $row) {
            $periodKey = (string) ($row['period_key'] ?? '');
            $compareKey = $periodKey !== '' ? self::shiftPeriodKey($periodKey, $granularity, $mode) : null;
            $compareRow = $compareKey !== null
                ? ($lookup[self::rowKey($row['base'] ?? '', $compareKey)] ?? null)
                : null;
            $raw = is_array($row['values'] ?? null) ? $row['values'] : [];
            $compare = is_array($compareRow['values'] ?? null) ? $compareRow['values'] : [];
            $joined[] = [
                'label' => (string) ($row['label'] ?? ''),
                'base' => (string) ($row['base'] ?? ''),
                'period_key' => $periodKey,
                'period_start' => self::periodStart($periodKey, $granularity),
                'raw' => $raw,
                'compare' => $compare,
            ];
        }

        if ($display === 'latest') {
            $joined = self::collapseToLatest($joined);
        }

        if ($sort === 'period_asc') {
            $joined = self::sortByPeriod($joined);
            if ($limit > 0) {
                $joined = self::takeLatestPeriods($joined, $limit);
            }
        } else {
            $joined = self::sortRows($joined, $sort, $display);
            if ($limit > 0 && count($joined) > $limit) {
                if ($display === 'series' && ! self::isValueSort($sort)) {
                    $joined = array_slice($joined, -$limit);
                } else {
                    $joined = array_slice($joined, 0, $limit);
                }
            }
            if ($display === 'series' && self::isValueSort($sort) === false) {
                $joined = self::sortByPeriod($joined);
            }
        }

        $categories = [];
        $periods = [];
        $rawValues = [];
        $compareValues = [];
        $changePercents = [];
        foreach ($metrics as $index => $metric) {
            $rawValues[$index] = [];
            $compareValues[$index] = [];
            $changePercents[$index] = [];
        }
        foreach ($joined as $row) {
            $label = (string) $row['label'];
            if ($display === 'latest' && (string) $row['base'] !== '') {
                $label = (string) $row['base'];
            }
            $categories[] = $label !== '' ? $label : '未分类';
            $periods[] = [
                'key' => (string) $row['period_key'],
                'label' => $categories[count($categories) - 1],
                'period_start' => (string) $row['period_start'],
            ];
            foreach ($metrics as $index => $metric) {
                $current = self::asNumber($row['raw'][$index] ?? null);
                $compare = array_key_exists($index, $row['compare'])
                    ? self::asNumber($row['compare'][$index] ?? null)
                    : null;
                $rawValues[$index][] = $current;
                $compareValues[$index][] = $compare;
                $changePercents[$index][] = self::changePercent($current, $compare);
            }
        }

        $series = [];
        foreach ($metrics as $index => $metric) {
            $fieldId = '';
            foreach (['fieldId', 'field_code'] as $key) {
                if (isset($metric[$key]) && is_string($metric[$key]) && trim($metric[$key]) !== '') {
                    $fieldId = trim($metric[$key]);
                    break;
                }
            }
            $series[] = [
                'fieldId' => $fieldId,
                'name' => (string) ($metric['name'] ?? $fieldId),
                'aggregation' => (string) ($metric['aggregation'] ?? 'sum'),
                'values' => $rawValues[$index],
                'rawValues' => $rawValues[$index],
                'compareValues' => $compareValues[$index],
                'changePercents' => $changePercents[$index],
            ];
        }

        return [
            'categories' => $categories,
            'periods' => $periods,
            'series' => $series,
        ];
    }

    public static function changePercent(float|int|null $current, float|int|null $compare): ?float
    {
        if ($current === null || $compare === null) {
            return null;
        }
        $compare = (float) $compare;
        $current = (float) $current;
        if (! is_finite($compare) || ! is_finite($current) || $compare == 0.0) {
            return null;
        }

        return (($current - $compare) / $compare) * 100.0;
    }

    public static function periodKey(\DateTimeImmutable $date, string $granularity): string
    {
        $year = $date->format('Y');
        $month = $date->format('m');
        $day = $date->format('d');

        return match ($granularity) {
            'year' => $year,
            'year_quarter' => $year.'-Q'.(string) (int) ceil(((int) $date->format('n')) / 3),
            'year_week' => $year.'-W'.str_pad((string) (int) ceil(((int) $date->format('z') + 1) / 7), 2, '0', STR_PAD_LEFT),
            'year_month_day' => $year.'-'.$month.'-'.$day,
            default => $year.'-'.$month,
        };
    }

    public static function periodStart(string $key, string $granularity): string
    {
        $date = self::parsePeriodStart($key, $granularity);

        return $date ? $date->format('Y-m-d') : '';
    }

    public static function shiftPeriodKey(string $key, string $granularity, string $mode): ?string
    {
        $start = self::parsePeriodStart($key, $granularity);
        if ($start === null) {
            return null;
        }
        $shifted = self::shiftDate($start, $mode, $granularity);

        return $shifted ? self::periodKey($shifted, $granularity) : null;
    }

    /**
     * @param  list<array<string, mixed>>  $filters
     * end 为不含的下一时刻。小于等于某天、区间结束日会收到次日零点。
     *
     * @return array{start: \DateTimeImmutable|null, end: \DateTimeImmutable|null}
     */
    public static function resolveTimeBounds(array $filters, string $fieldKey, string $timeField): array
    {
        $tz = new \DateTimeZone('Asia/Shanghai');
        $start = null;
        $end = null;
        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            $code = isset($filter[$fieldKey]) && is_string($filter[$fieldKey]) ? trim($filter[$fieldKey]) : '';
            if ($code !== $timeField) {
                continue;
            }
            $operator = isset($filter['operator']) && is_string($filter['operator']) ? trim($filter['operator']) : '';
            $window = self::relativeWindow($operator, $tz);
            if ($window !== null) {
                $start = self::minDate($start, $window[0]);
                $end = self::maxDate($end, $window[1]);

                continue;
            }
            $values = self::normalizeFilterValues($filter['value'] ?? null);
            if ($operator === 'between') {
                $start = self::minDate($start, self::parseDate($values[0] ?? '', $tz));
                $inclusiveEnd = self::parseDate($values[1] ?? '', $tz);
                $end = self::maxDate($end, $inclusiveEnd?->modify('+1 day'));

                continue;
            }
            $first = self::parseDate($values[0] ?? '', $tz);
            if ($first === null) {
                continue;
            }
            if (in_array($operator, ['gte', 'gt', 'eq', 'in'], true)) {
                $start = self::minDate($start, $first);
            }
            if ($operator === 'lt') {
                $end = self::maxDate($end, $first);
            } elseif (in_array($operator, ['lte', 'eq', 'in'], true)) {
                $end = self::maxDate($end, $first->modify('+1 day'));
            }
        }

        return ['start' => $start, 'end' => $end];
    }

    /**
     * @return array{0: \DateTimeImmutable, 1: \DateTimeImmutable}|null
     */
    private static function relativeWindow(string $operator, \DateTimeZone $tz): ?array
    {
        $now = new \DateTimeImmutable('now', $tz);
        $today = $now->setTime(0, 0, 0);

        return match ($operator) {
            'today' => [$today, $today->modify('+1 day')],
            'yesterday' => [$today->modify('-1 day'), $today],
            'this_week' => (static function () use ($today) {
                $dow = (int) $today->format('N');
                $monday = $today->modify('-'.($dow - 1).' days');

                return [$monday, $monday->modify('+7 days')];
            })(),
            'this_month' => [
                $today->modify('first day of this month')->setTime(0, 0, 0),
                $today->modify('first day of next month')->setTime(0, 0, 0),
            ],
            'this_quarter' => (static function () use ($today) {
                $month = (int) $today->format('n');
                $qStart = (int) (floor(($month - 1) / 3) * 3) + 1;
                $start = $today->setDate((int) $today->format('Y'), $qStart, 1)->setTime(0, 0, 0);

                return [$start, $start->modify('+3 months')];
            })(),
            'this_year' => [
                $today->setDate((int) $today->format('Y'), 1, 1)->setTime(0, 0, 0),
                $today->setDate((int) $today->format('Y') + 1, 1, 1)->setTime(0, 0, 0),
            ],
            default => null,
        };
    }

    private static function shiftDate(\DateTimeImmutable $date, string $mode, string $granularity): ?\DateTimeImmutable
    {
        if ($mode === self::MODE_YOY) {
            return self::shiftCalendarMonths($date, -12);
        }
        if ($mode !== self::MODE_MOM) {
            return null;
        }

        return match ($granularity) {
            'year' => self::shiftCalendarMonths($date, -12),
            'year_quarter' => self::shiftCalendarMonths($date, -3),
            'year_week' => $date->modify('-7 days'),
            'year_month_day' => $date->modify('-1 day'),
            default => self::shiftCalendarMonths($date, -1),
        };
    }

    /** 月末/闰日回退到目标月的最后一天，避免 PHP modify('-1 month') 溢出到下月。 */
    private static function shiftCalendarMonths(\DateTimeImmutable $date, int $deltaMonths): \DateTimeImmutable
    {
        $year = (int) $date->format('Y');
        $month = (int) $date->format('n') + $deltaMonths;
        $day = (int) $date->format('j');
        while ($month > 12) {
            $month -= 12;
            $year++;
        }
        while ($month < 1) {
            $month += 12;
            $year--;
        }
        $monthStart = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), $date->getTimezone());
        $lastDay = (int) $monthStart->format('t');

        return $date->setDate($year, $month, min($day, $lastDay))->setTime(0, 0, 0);
    }

    private static function parsePeriodStart(string $key, string $granularity): ?\DateTimeImmutable
    {
        $tz = new \DateTimeZone('Asia/Shanghai');
        $key = trim($key);
        if ($key === '') {
            return null;
        }

        try {
            return match ($granularity) {
                'year' => new \DateTimeImmutable($key.'-01-01', $tz),
                'year_quarter' => (static function () use ($key, $tz) {
                    if (! preg_match('/^(\d{4})-Q([1-4])$/', $key, $m)) {
                        return null;
                    }
                    $month = ((int) $m[2] - 1) * 3 + 1;

                    return new \DateTimeImmutable(sprintf('%s-%02d-01', $m[1], $month), $tz);
                })(),
                'year_week' => (static function () use ($key, $tz) {
                    if (! preg_match('/^(\d{4})-W(\d{2})$/', $key, $m)) {
                        return null;
                    }
                    $day = ((int) $m[2] - 1) * 7 + 1;

                    return (new \DateTimeImmutable($m[1].'-01-01', $tz))->modify('+'.($day - 1).' days');
                })(),
                'year_month_day' => new \DateTimeImmutable($key, $tz),
                default => new \DateTimeImmutable($key.'-01', $tz),
            };
        } catch (\Exception $e) {
            return null;
        }
    }

    private static function parseDate(string $value, \DateTimeZone $tz): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1) {
                return new \DateTimeImmutable(substr($value, 0, 10), $tz);
            }

            return new \DateTimeImmutable($value, $tz);
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private static function normalizeFilterValues(mixed $value): array
    {
        $list = is_array($value) ? $value : [$value];
        $out = [];
        foreach ($list as $item) {
            if ($item === null || is_bool($item)) {
                $out[] = '';

                continue;
            }
            if (is_scalar($item)) {
                $out[] = trim((string) $item);
            }
        }

        return $out;
    }

    private static function minDate(?\DateTimeImmutable $current, ?\DateTimeImmutable $next): ?\DateTimeImmutable
    {
        if ($next === null) {
            return $current;
        }
        if ($current === null || $next < $current) {
            return $next;
        }

        return $current;
    }

    private static function maxDate(?\DateTimeImmutable $current, ?\DateTimeImmutable $next): ?\DateTimeImmutable
    {
        if ($next === null) {
            return $current;
        }
        if ($current === null || $next > $current) {
            return $next;
        }

        return $current;
    }

    private static function rowKey(string $base, string $periodKey): string
    {
        return $base."\0".$periodKey;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function collapseToLatest(array $rows): array
    {
        $latest = '';
        foreach ($rows as $row) {
            $start = (string) ($row['period_start'] ?? '');
            if ($start !== '' && $start > $latest) {
                $latest = $start;
            }
        }
        if ($latest === '') {
            return $rows;
        }
        $out = [];
        foreach ($rows as $row) {
            if ((string) ($row['period_start'] ?? '') === $latest) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function sortByPeriod(array $rows): array
    {
        usort($rows, static function (array $a, array $b): int {
            $byStart = strcmp((string) ($a['period_start'] ?? ''), (string) ($b['period_start'] ?? ''));
            if ($byStart !== 0) {
                return $byStart;
            }

            return strcmp((string) ($a['period_key'] ?? ''), (string) ($b['period_key'] ?? ''));
        });

        return $rows;
    }

    /**
     * 对比完成后再截取最近 N 个连续时间桶，同一桶内的分类行全部保留。
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function takeLatestPeriods(array $rows, int $limit): array
    {
        $starts = [];
        foreach ($rows as $row) {
            $key = (string) ($row['period_key'] ?? '');
            $start = (string) ($row['period_start'] ?? '');
            if (! array_key_exists($key, $starts) || $start > $starts[$key]) {
                $starts[$key] = $start;
            }
        }
        $keys = array_keys($starts);
        usort($keys, static fn (string $a, string $b): int => strcmp($starts[$a], $starts[$b]));
        if (count($keys) > $limit) {
            $keys = array_slice($keys, -$limit);
        }
        $keep = array_fill_keys($keys, true);
        $out = [];
        foreach ($rows as $row) {
            if (isset($keep[(string) ($row['period_key'] ?? '')])) {
                $out[] = $row;
            }
        }

        return self::sortByPeriod($out);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function sortRows(array $rows, string $sort, string $display): array
    {
        $sort = trim($sort);
        if ($display === 'series' && ! self::isValueSort($sort) && ! in_array($sort, ['name_asc', 'name_desc'], true)) {
            usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['period_start'], (string) $b['period_start']));

            return $rows;
        }
        $dir = str_contains($sort, 'asc') ? 1 : -1;
        $byName = str_starts_with($sort, 'name_');
        $byChange = str_starts_with($sort, 'change_');
        usort($rows, static function (array $a, array $b) use ($dir, $byName, $byChange): int {
            if ($byName) {
                return strcmp((string) $a['label'], (string) $b['label']) * $dir;
            }
            $av = $byChange
                ? self::changePercent(self::asNumber($a['raw'][0] ?? null), self::asNumber($a['compare'][0] ?? null))
                : self::asNumber($a['raw'][0] ?? null);
            $bv = $byChange
                ? self::changePercent(self::asNumber($b['raw'][0] ?? null), self::asNumber($b['compare'][0] ?? null))
                : self::asNumber($b['raw'][0] ?? null);
            if ($av === null && $bv === null) {
                return 0;
            }
            if ($av === null) {
                return 1;
            }
            if ($bv === null) {
                return -1;
            }

            return $av <=> $bv ? ($av <=> $bv) * $dir : 0;
        });

        return $rows;
    }

    private static function isValueSort(string $sort): bool
    {
        return in_array($sort, ['metric_desc', 'metric_asc', 'change_desc', 'change_asc'], true);
    }

    private static function asNumber(mixed $value): float|int|null
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? $value : null;
        }
        if (is_numeric($value)) {
            return (float) $value;
        }

        return null;
    }
}
