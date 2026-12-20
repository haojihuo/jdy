<?php

namespace App\Services\Dashboard;

use App\Services\Flow\FieldTypeToMysql;
use App\Services\Tenant\TenantDataPlane;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;

/**
 * 仪表盘读数据工厂输出表（只读最近一次物化结果，不触发数据流运行）。
 *
 * 契约要点：
 * - 调用方只传 app_id / flow_id / field_code，物理表名与列名由服务端解析；
 * - 返回行以 field_code 为 key（不是 field_name）；
 * - latest_n：先服务端 filters → 再 df_created_at DESC, id DESC 取最新 N 条 → 再对这 N 条做展示排序；
 * - 分页/限量在服务端收口，不会把全表读到调用方。
 */
final class DashboardOutputQueryService
{
    public const MAX_LATEST_N = 500;

    public const MAX_PER_PAGE = 500;

    public const MAX_DISTINCT_PER_FIELD = 500;

    /** 非 latest_n 场景下单次查询的最大返回行数（图表/指标卡全量取数上限）。 */
    public const MAX_ROWS = 50000;

    /** 聚合类目上限，与 forms 仪表盘聚合对齐。 */
    public const MAX_AGGREGATE_CATEGORIES = 2000;

    public function __construct(
        private readonly DashboardOutputTableResolver $resolver,
        private readonly DashboardOutputFilterCompiler $filters,
        private readonly TenantDataPlane $dataPlane,
    ) {}

    /**
     * @return list<array{flow_id: int, flow_name: string, dataset_name: string, table_name: string, last_update_time: string|null, status: string, last_run_status: string|null, field_count: int}>
     */
    public function listFlows(int $appId, ?int $companyId, string $keyword = '', int $limit = 200): array
    {
        return $this->resolver->listAvailableFlows($appId, $companyId, $keyword, $limit);
    }

    /**
     * 输出表字段 schema：field_code 为唯一 key，field_name 仅展示，field_type 决定组件/筛选类型。
     *
     * @return array{flow_id: int, flow_name: string, dataset_name: string, last_update_time: string|null, fields: list<array{field_code: string, field_name: string, field_type: string}>}
     */
    public function fields(int $appId, int $flowId, ?int $companyId): array
    {
        $ctx = $this->resolver->resolve($appId, $flowId, $companyId);

        return [
            'flow_id' => $ctx['flow_id'],
            'flow_name' => $ctx['flow_name'],
            'dataset_name' => $ctx['dataset_name'],
            'last_update_time' => $ctx['last_update_time'],
            'fields' => $ctx['fields'],
            'source_forms' => Jdy2FlowSourceForms::of($flowId), // jdy2-xj
            'all_grouped' => Jdy2FlowSourceForms::allGrouped($flowId), // jdy2-xj: custom pages
        ];
    }

    /**
     * @param  list<string>  $fieldCodes  空数组表示取全部登记字段
     * @param  list<array<string, mixed>>  $filters
     * @return array{
     *   flow_id: int,
     *   flow_name: string,
     *   dataset_name: string,
     *   last_update_time: string|null,
     *   fields: list<array{field_code: string, field_name: string, field_type: string}>,
     *   items: list<array<string, mixed>>,
     *   page: int,
     *   per_page: int,
     *   total: int,
     *   has_more: bool
     * }
     */
    public function rows(
        int $appId,
        int $flowId,
        ?int $companyId,
        array $fieldCodes,
        array $filters,
        string $sortField,
        string $sortOrder,
        int $page,
        int $perPage,
        int $latestN,
        ?array $filterGroup = null
    ): array {
        $ctx = $this->resolver->resolve($appId, $flowId, $companyId);
        $types = $ctx['types'];

        $selected = $this->resolveSelectedFields($ctx['fields'], $fieldCodes);
        $selectedCodes = array_map(static fn (array $f) => $f['field_code'], $selected);

        $sortField = trim($sortField);
        if ($sortField !== '' && ! array_key_exists($sortField, $types)) {
            throw new \InvalidArgumentException('排序字段不在输出表字段范围内：'.$sortField);
        }
        $sortDir = $sortOrder === 'asc' ? 'asc' : 'desc';

        $db = $this->dataPlane->db($companyId);
        $table = $ctx['table'];

        // 排序列可能不在展示字段里，先查出来再裁剪
        $physicalSelect = $selectedCodes;
        if ($sortField !== '' && ! in_array($sortField, $physicalSelect, true)) {
            $physicalSelect[] = $sortField;
        }
        foreach ([DashboardOutputTableResolver::ORDER_CREATED_AT, DashboardOutputTableResolver::ORDER_ID] as $orderCol) {
            if ($this->hasOrderColumn($ctx, $orderCol) && ! in_array($orderCol, $physicalSelect, true)) {
                $physicalSelect[] = $orderCol;
            }
        }
        if ($physicalSelect === []) {
            $physicalSelect = ['*'];
        }

        $latestN = max(0, min(self::MAX_LATEST_N, $latestN));
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));
        $page = max(1, $page);

        if ($latestN > 0) {
            $inner = $db->table($table)->select($physicalSelect);
            $this->filters->apply($inner, $filters, $types);
            if ($filterGroup !== null) {
                $this->filters->applyGroup($inner, $filterGroup, $types);
            }
            $this->applyLatestOrder($inner, $ctx);
            $inner->limit($latestN);

            // 展示排序只作用在这 N 条窗口上；合计由调用方基于同一批行计算
            $outer = $db->query()->fromSub($inner, 'w');
            if ($sortField !== '') {
                $outer->orderBy($sortField, $sortDir);
            } else {
                $this->applyLatestOrder($outer, $ctx);
            }

            $rawRows = $outer->get();
            $items = $this->mapRows($rawRows, $selected);

            return [
                'flow_id' => $ctx['flow_id'],
                'flow_name' => $ctx['flow_name'],
                'dataset_name' => $ctx['dataset_name'],
                'last_update_time' => $ctx['last_update_time'],
                'fields' => $selected,
                'items' => $items,
                'page' => 1,
                'per_page' => $latestN,
                'total' => count($items),
                'has_more' => false,
            ];
        }

        $countQuery = $db->table($table);
        $this->filters->apply($countQuery, $filters, $types);
        if ($filterGroup !== null) {
            $this->filters->applyGroup($countQuery, $filterGroup, $types);
        }
        $total = (int) $countQuery->count();

        $query = $db->table($table)->select($physicalSelect);
        $this->filters->apply($query, $filters, $types);
        if ($filterGroup !== null) {
            $this->filters->applyGroup($query, $filterGroup, $types);
        }
        if ($sortField !== '') {
            $query->orderBy($sortField, $sortDir);
        }
        $this->applyLatestOrder($query, $ctx);

        $offset = ($page - 1) * $perPage;
        $rawRows = $query->offset($offset)->limit($perPage)->get();
        $items = $this->mapRows($rawRows, $selected);

        return [
            'flow_id' => $ctx['flow_id'],
            'flow_name' => $ctx['flow_name'],
            'dataset_name' => $ctx['dataset_name'],
            'last_update_time' => $ctx['last_update_time'],
            'fields' => $selected,
            'items' => $items,
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'has_more' => ($offset + count($items)) < $total,
        ];
    }

    /**
     * 筛选组件下拉选项：按字段去重，逐字段限量，不回传整表。
     *
     * @param  list<string>  $fieldCodes
     * @param  list<array<string, mixed>>  $filters
     * @return list<array<string, string>> 每行形如 ['field_code' => '取值']
     */
    public function fieldDistinct(
        int $appId,
        int $flowId,
        ?int $companyId,
        array $fieldCodes,
        array $filters,
        int $limitPerField,
        int $skip = 0,
        string $keyword = ''
    ): array {
        $ctx = $this->resolver->resolve($appId, $flowId, $companyId);
        $types = $ctx['types'];
        // 对外每页最多 500；允许多取 1 条，供调用方判断 has_more。
        $limitPerField = max(1, min(self::MAX_DISTINCT_PER_FIELD + 1, $limitPerField));
        $skip = max(0, $skip);
        $keyword = trim($keyword);

        $codes = [];
        foreach ($fieldCodes as $code) {
            if (! is_string($code)) {
                continue;
            }
            $code = trim($code);
            if ($code === '' || in_array($code, $codes, true)) {
                continue;
            }
            if (! array_key_exists($code, $types)) {
                throw new \InvalidArgumentException('去重字段不在输出表字段范围内：'.$code);
            }
            $codes[] = $code;
        }
        if ($codes === []) {
            return [];
        }

        $db = $this->dataPlane->db($companyId);
        $rows = [];
        foreach ($codes as $code) {
            $wrapped = $db->getQueryGrammar()->wrap($code);
            $textExpr = $this->distinctNormalizedTextExpression($wrapped);
            $query = $db->table($ctx['table'])->selectRaw($textExpr.' as '.$wrapped)->distinct();
            $this->filters->apply($query, $filters, $types);
            $query->whereRaw($textExpr.' <> ?', ['']);
            $this->applyDistinctKeyword($query, $textExpr, $keyword);
            $query->orderByRaw($textExpr);
            if ($skip > 0) {
                $query->offset($skip);
            }
            $query->limit($limitPerField);

            foreach ($query->get() as $raw) {
                $text = $this->scalarText(((array) $raw)[$code] ?? null);
                if ($text === '') {
                    continue;
                }
                $rows[] = [$code => $text];
            }
        }

        return $rows;
    }

    /**
     * 通用聚合：筛选 → 按维度分组 → 指标汇总 → 排序 → TopN。
     * 不回原始行；仅扁平输出表。
     *
     * @param  list<array<string, mixed>>  $filters
     * @param  list<array<string, mixed>>  $dimensions
     * @param  list<array<string, mixed>>  $metrics
     * @param  array<string, mixed>  $comparison
     * @return array{
     *   categories: list<string>,
     *   periods: list<array{key: string, label: string, period_start: string}>,
     *   series: list<array<string, mixed>>,
     *   totals: array<string, float|int>,
     *   last_update_time: string|null,
     *   comparison: array{mode: string, time_field: string, granularity: string, display: string}
     * }
     */
    public function aggregate(
        int $appId,
        int $flowId,
        ?int $companyId,
        array $filters,
        array $dimensions,
        array $metrics,
        string $sort,
        int $limit,
        array $comparison = [],
        ?array $filterGroup = null
    ): array {
        $ctx = $this->resolver->resolve($appId, $flowId, $companyId);
        $types = $ctx['types'];
        $dimensions = $this->normalizeAggregateDimensions($dimensions, $types);
        $metrics = $this->normalizeAggregateMetrics($metrics, $types);
        if ($metrics === []) {
            throw new \InvalidArgumentException('metrics is required');
        }
        $sort = $this->normalizeAggregateSort($sort);
        $limit = $limit > 0 ? min(self::MAX_AGGREGATE_CATEGORIES, $limit) : 0;
        $comparison = $this->resolveAggregateComparison($comparison, $dimensions, $types);

        $db = $this->dataPlane->db($companyId);
        $query = $db->table($ctx['table']);
        $this->filters->apply($query, $filters, $types);
        if ($filterGroup !== null) {
            $this->filters->applyGroup($query, $filterGroup, $types);
        }

        $totalSelects = [];
        foreach ($metrics as $index => $metric) {
            $totalSelects[] = $this->metricSql(
                $query->getGrammar()->wrap($metric['field_code']),
                $types[$metric['field_code']],
                $metric['aggregation']
            ).' as `m'.$index.'`';
        }
        $totalRow = (array) ((clone $query)->selectRaw(implode(', ', $totalSelects))->first() ?? []);
        $totals = [];
        foreach ($metrics as $index => $metric) {
            $totals[$metric['field_code']] = $this->asAggregateNumber($totalRow['m'.$index] ?? 0);
        }

        $compareActive = DashboardAggregateComparison::isActive($comparison);
        $displayRows = $this->fetchAggregateGroups(
            $query,
            $dimensions,
            $metrics,
            $types,
            $comparison,
            $compareActive ? '' : $sort,
            $compareActive ? 0 : $limit
        );

        if (! $compareActive) {
            return $this->packAggregateResult($displayRows, $metrics, $totals, $ctx['last_update_time'], $comparison);
        }

        $expanded = DashboardAggregateComparison::expandFilters(
            $filters,
            'field_code',
            $comparison['time_field'],
            $comparison['mode'],
            $comparison['granularity']
        );
        $expandedGroup = DashboardAggregateComparison::expandFilterGroup(
            $filterGroup,
            'field_code',
            $comparison['time_field'],
            $comparison['mode'],
            $comparison['granularity']
        );
        $lookupRows = $displayRows;
        if ($expanded !== $filters || $expandedGroup !== $filterGroup) {
            $lookupQuery = $db->table($ctx['table']);
            $this->filters->apply($lookupQuery, $expanded, $types);
            if ($expandedGroup !== null) {
                $this->filters->applyGroup($lookupQuery, $expandedGroup, $types);
            }
            $lookupRows = $this->fetchAggregateGroups(
                $lookupQuery,
                $dimensions,
                $metrics,
                $types,
                $comparison,
                '',
                0
            );
        }
        $finished = DashboardAggregateComparison::finish(
            $displayRows,
            $lookupRows,
            $metrics,
            $comparison,
            $sort,
            $limit
        );

        return [
            'categories' => $finished['categories'],
            'periods' => $finished['periods'],
            'series' => $finished['series'],
            'totals' => $totals,
            'last_update_time' => $ctx['last_update_time'],
            'comparison' => $comparison,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $dimensions
     * @param  array<string, string>  $types
     * @return list<array{field_code: string, dateGranularity: string, dateFormat: string}>
     */
    private function normalizeAggregateDimensions(array $dimensions, array $types): array
    {
        $out = [];
        foreach ($dimensions as $dimension) {
            if (! is_array($dimension)) {
                continue;
            }
            $code = $this->readFieldCode($dimension);
            if ($code === '') {
                continue;
            }
            if (! array_key_exists($code, $types)) {
                throw new \InvalidArgumentException('维度字段不在输出表字段范围内：'.$code);
            }
            $granularity = isset($dimension['dateGranularity']) && is_string($dimension['dateGranularity'])
                ? trim($dimension['dateGranularity'])
                : 'year_month';
            $format = isset($dimension['dateFormat']) && is_string($dimension['dateFormat'])
                ? trim($dimension['dateFormat'])
                : '';
            $out[] = [
                'field_code' => $code,
                'dateGranularity' => $granularity !== '' ? $granularity : 'year_month',
                'dateFormat' => $format,
            ];
            if (count($out) >= 2) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $metrics
     * @param  array<string, string>  $types
     * @return list<array{field_code: string, aggregation: string, name: string}>
     */
    private function normalizeAggregateMetrics(array $metrics, array $types): array
    {
        $allowed = ['sum', 'avg', 'count', 'distinct_count', 'min', 'max'];
        $out = [];
        foreach ($metrics as $metric) {
            if (! is_array($metric)) {
                continue;
            }
            $code = $this->readFieldCode($metric);
            if ($code === '') {
                continue;
            }
            if (! array_key_exists($code, $types)) {
                throw new \InvalidArgumentException('指标字段不在输出表字段范围内：'.$code);
            }
            $aggregation = isset($metric['aggregation']) && is_string($metric['aggregation'])
                ? trim($metric['aggregation'])
                : 'sum';
            if (! in_array($aggregation, $allowed, true)) {
                $aggregation = 'sum';
            }
            $name = '';
            if (isset($metric['name']) && is_string($metric['name']) && trim($metric['name']) !== '') {
                $name = trim($metric['name']);
            }
            $out[] = [
                'field_code' => $code,
                'aggregation' => $aggregation,
                'name' => $name !== '' ? $name : $code,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function readFieldCode(array $item): string
    {
        foreach (['field_code', 'fieldId'] as $key) {
            if (isset($item[$key]) && is_string($item[$key]) && trim($item[$key]) !== '') {
                return trim($item[$key]);
            }
        }

        return '';
    }

    private function normalizeAggregateSort(string $sort): string
    {
        $sort = trim($sort);
        if (in_array($sort, ['metric_desc', 'metric_asc', 'name_asc', 'name_desc', 'change_desc', 'change_asc', 'period_asc', 'default', 'desc', 'asc'], true)) {
            return $sort === 'default' || $sort === 'desc' ? 'metric_desc' : ($sort === 'asc' ? 'metric_asc' : $sort);
        }

        return 'metric_desc';
    }

    /**
     * @param  array<string, mixed>  $comparison
     * @param  list<array{field_code: string, dateGranularity: string, dateFormat: string}>  $dimensions
     * @param  array<string, string>  $types
     * @return array{mode: string, time_field: string, granularity: string, display: string}
     */
    private function resolveAggregateComparison(array $comparison, array $dimensions, array $types): array
    {
        $comparison = DashboardAggregateComparison::normalize($comparison);
        if (! DashboardAggregateComparison::isActive($comparison)) {
            return $comparison;
        }
        foreach ($dimensions as $dimension) {
            if ($dimension['field_code'] !== $comparison['time_field']) {
                continue;
            }
            if (! $this->isDateType($types[$dimension['field_code']] ?? '')) {
                $comparison['mode'] = DashboardAggregateComparison::MODE_NONE;

                return $comparison;
            }
            $granularity = $dimension['dateGranularity'] !== '' ? $dimension['dateGranularity'] : $comparison['granularity'];
            $comparison['granularity'] = in_array($granularity, DashboardAggregateComparison::GRANULARITIES, true)
                ? $granularity
                : 'year_month';

            return $comparison;
        }
        $comparison['mode'] = DashboardAggregateComparison::MODE_NONE;

        return $comparison;
    }

    /**
     * @param  list<array{field_code: string, dateGranularity: string, dateFormat: string}>  $dimensions
     * @param  list<array{field_code: string, aggregation: string, name: string}>  $metrics
     * @param  array<string, string>  $types
     * @param  array{mode: string, time_field: string, granularity: string, display: string}  $comparison
     * @return list<array{label: string, base: string, period_key: string, values: list<float|int>}>
     */
    private function fetchAggregateGroups(
        Builder $query,
        array $dimensions,
        array $metrics,
        array $types,
        array $comparison,
        string $sort,
        int $limit
    ): array {
        $grammar = $query->getGrammar();
        $dimSqls = [];
        $baseSqls = [];
        $pkSql = "''";
        $timeField = DashboardAggregateComparison::isActive($comparison) ? $comparison['time_field'] : '';
        foreach ($dimensions as $dimension) {
            $sql = $this->dimensionSql(
                $grammar->wrap($dimension['field_code']),
                $types[$dimension['field_code']],
                $dimension['dateGranularity'],
                $dimension['dateFormat']
            );
            $dimSqls[] = $sql;
            if ($timeField !== '' && $dimension['field_code'] === $timeField) {
                $pkSql = $this->datePeriodKeySql(
                    $grammar->wrap($dimension['field_code']),
                    $comparison['granularity']
                );
            } else {
                $baseSqls[] = $sql;
            }
        }
        $dimSql = $this->concatDimSql($dimSqls, "'数据'");
        $baseSql = $this->concatDimSql($baseSqls, "''");

        $selects = [
            $dimSql.' as `__dim`',
            $baseSql.' as `__base`',
            $pkSql.' as `__pk`',
        ];
        foreach ($metrics as $index => $metric) {
            $selects[] = $this->metricSql(
                $grammar->wrap($metric['field_code']),
                $types[$metric['field_code']],
                $metric['aggregation']
            ).' as `m'.$index.'`';
        }

        $groupedQuery = (clone $query)->selectRaw(implode(', ', $selects));
        $groupParts = [];
        if ($dimSqls !== []) {
            $groupParts[] = $dimSql;
            if (count($dimSqls) > 1) {
                // 名称仅用于展示，追加各维度的分组表达式，避免拼接后同名的组合合并。
                $groupParts = array_merge($groupParts, $dimSqls);
            }
        }
        if ($timeField !== '') {
            $groupParts[] = $pkSql;
            $groupParts[] = $baseSql;
        }
        if ($groupParts !== []) {
            $groupedQuery->groupByRaw(implode(', ', $groupParts));
        }
        if ($sort !== '') {
            $groupedQuery->orderByRaw($this->aggregateOrderSql($sort));
        }
        $compareActive = DashboardAggregateComparison::isActive($comparison);
        $unorderedCap = self::MAX_AGGREGATE_CATEGORIES * 2;
        if ($compareActive) {
            $groupedQuery->limit(self::MAX_AGGREGATE_CATEGORIES + 1);
        } elseif ($limit > 0) {
            $groupedQuery->limit($limit);
        } else {
            $groupedQuery->limit($unorderedCap + 1);
        }
        $grouped = $groupedQuery->get();

        $rows = [];
        foreach ($grouped as $raw) {
            $arr = (array) $raw;
            $label = trim((string) ($arr['__dim'] ?? ''));
            $values = [];
            foreach ($metrics as $index => $metric) {
                $values[] = $this->asAggregateNumber($arr['m'.$index] ?? 0);
            }
            $rows[] = [
                'label' => $label !== '' ? $label : '未分类',
                'base' => trim((string) ($arr['__base'] ?? '')),
                'period_key' => trim((string) ($arr['__pk'] ?? '')),
                'values' => $values,
            ];
        }
        if ($compareActive && count($rows) > self::MAX_AGGREGATE_CATEGORIES) {
            throw new \RuntimeException('AGGREGATE_CATEGORY_LIMIT_EXCEEDED');
        }
        if (! $compareActive && $limit <= 0 && count($rows) > $unorderedCap) {
            throw new \RuntimeException('AGGREGATE_CATEGORY_LIMIT_EXCEEDED');
        }

        return $rows;
    }

    /**
     * @param  list<string>  $parts
     */
    private function concatDimSql(array $parts, string $emptySql): string
    {
        if ($parts === []) {
            return $emptySql;
        }
        if (count($parts) === 1) {
            return $parts[0];
        }

        return 'CONCAT('.$parts[0].", ' / ', ".$parts[1].')';
    }

    private function datePeriodKeySql(string $col, string $granularity): string
    {
        $dt = "CAST({$col} AS DATETIME)";
        $year = "DATE_FORMAT({$dt}, '%Y')";
        $month = "DATE_FORMAT({$dt}, '%m')";
        $day = "DATE_FORMAT({$dt}, '%d')";
        $quarter = "QUARTER({$dt})";
        $week = "LPAD(CEIL(DAYOFYEAR({$dt}) / 7), 2, '0')";

        return "CASE WHEN {$col} IS NULL THEN '' ELSE ".match ($granularity) {
            'year' => $year,
            'year_quarter' => "CONCAT({$year}, '-Q', {$quarter})",
            'year_week' => "CONCAT({$year}, '-W', {$week})",
            'year_month_day' => "CONCAT({$year}, '-', {$month}, '-', {$day})",
            default => "CONCAT({$year}, '-', {$month})",
        }.' END';
    }

    /**
     * @param  list<array{label: string, base: string, period_key: string, values: list<float|int>}>  $rows
     * @param  list<array{field_code: string, aggregation: string, name: string}>  $metrics
     * @param  array<string, float|int>  $totals
     * @param  array{mode: string, time_field: string, granularity: string, display: string}  $comparison
     * @return array<string, mixed>
     */
    private function packAggregateResult(
        array $rows,
        array $metrics,
        array $totals,
        ?string $lastUpdateTime,
        array $comparison
    ): array {
        $categories = [];
        $seriesValues = [];
        foreach ($metrics as $index => $metric) {
            $seriesValues[$index] = [];
        }
        foreach ($rows as $row) {
            $categories[] = $row['label'] !== '' ? $row['label'] : '未分类';
            foreach ($metrics as $index => $metric) {
                $seriesValues[$index][] = $row['values'][$index] ?? 0;
            }
        }
        $series = [];
        foreach ($metrics as $index => $metric) {
            $series[] = [
                'fieldId' => $metric['field_code'],
                'name' => $metric['name'],
                'aggregation' => $metric['aggregation'],
                'values' => $seriesValues[$index],
            ];
        }

        return [
            'categories' => $categories,
            'periods' => [],
            'series' => $series,
            'totals' => $totals,
            'last_update_time' => $lastUpdateTime,
            'comparison' => $comparison,
        ];
    }

    private function aggregateOrderSql(string $sort): string
    {
        return match ($sort) {
            'metric_asc' => '`m0` ASC, `__dim` ASC',
            'name_asc' => '`__dim` ASC',
            'name_desc' => '`__dim` DESC',
            default => '`m0` DESC, `__dim` ASC',
        };
    }

    private function dimensionSql(string $col, string $type, string $granularity, string $format): string
    {
        if ($this->isDateType($type)) {
            $bucket = $this->dateBucketSql($col, $granularity, $format);

            return "CASE WHEN {$col} IS NULL THEN '未分类' ELSE {$bucket} END";
        }

        return "CASE WHEN {$col} IS NULL OR TRIM(CAST({$col} AS CHAR)) = '' THEN '未分类' ELSE CAST({$col} AS CHAR) END";
    }

    private function dateBucketSql(string $col, string $granularity, string $format): string
    {
        $dt = "CAST({$col} AS DATETIME)";
        $year = "DATE_FORMAT({$dt}, '%Y')";
        $month = "DATE_FORMAT({$dt}, '%m')";
        $day = "DATE_FORMAT({$dt}, '%d')";
        $quarter = "QUARTER({$dt})";
        $week = "LPAD(CEIL(DAYOFYEAR({$dt}) / 7), 2, '0')";

        return match ($granularity) {
            'year' => $format === 'YYYY'
                ? $year
                : "CONCAT({$year}, '年')",
            'year_quarter' => $format === 'YYYY/Qq'
                ? "CONCAT({$year}, '/Q', {$quarter})"
                : "CONCAT({$year}, '年Q', {$quarter})",
            'year_week' => $format === 'YYYY/WW周'
                ? "CONCAT({$year}, '/', {$week}, '周')"
                : "CONCAT({$year}, '年第', {$week}, '周')",
            'year_month_day' => match ($format) {
                'YYYY-MM-DD' => "DATE_FORMAT({$dt}, '%Y-%m-%d')",
                'YYYY/MM/DD' => "DATE_FORMAT({$dt}, '%Y/%m/%d')",
                default => "CONCAT({$year}, '年', {$month}, '月', {$day}, '日')",
            },
            default => match ($format) {
                'YYYY/MM月' => "CONCAT({$year}, '/', {$month}, '月')",
                'YYYY/MM' => "CONCAT({$year}, '/', {$month})",
                'YY/MM' => "CONCAT(DATE_FORMAT({$dt}, '%y'), '/', {$month})",
                default => "CONCAT({$year}, '年', {$month}, '月')",
            },
        };
    }

    private function metricSql(string $col, string $type, string $aggregation): string
    {
        $numeric = $this->numericSql($col, $type);
        $empty = $this->isNumericType($type) || $this->isDateType($type)
            ? "{$col} IS NULL"
            : "({$col} IS NULL OR TRIM(CAST({$col} AS CHAR)) = '')";

        return match ($aggregation) {
            'avg' => "AVG({$numeric})",
            'min' => "MIN({$numeric})",
            'max' => "MAX({$numeric})",
            'count' => "SUM(CASE WHEN {$empty} THEN 0 ELSE 1 END)",
            'distinct_count' => "COUNT(DISTINCT CASE WHEN {$empty} THEN NULL ELSE TRIM(CAST({$col} AS CHAR)) END)",
            default => "SUM(CASE WHEN {$numeric} IS NULL THEN 0 ELSE {$numeric} END)",
        };
    }

    private function numericSql(string $col, string $type): string
    {
        if (in_array($type, [FieldTypeToMysql::TYPE_INTEGER, FieldTypeToMysql::TYPE_NUMBER, FieldTypeToMysql::TYPE_BOOLEAN], true)) {
            return $col;
        }

        return "CAST({$col} AS DECIMAL(24, 8))";
    }

    private function isDateType(string $type): bool
    {
        return in_array($type, [
            FieldTypeToMysql::TYPE_DATE,
            FieldTypeToMysql::TYPE_TIME,
            FieldTypeToMysql::TYPE_DATETIME,
        ], true);
    }

    private function isNumericType(string $type): bool
    {
        return in_array($type, [FieldTypeToMysql::TYPE_INTEGER, FieldTypeToMysql::TYPE_NUMBER], true);
    }

    private function asAggregateNumber(mixed $value): float|int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value) && is_finite($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            $number = (float) $value;

            return fmod($number, 1.0) === 0.0 ? (int) $number : $number;
        }

        return 0;
    }

    /**
     * @param  list<array{field_code: string, field_name: string, field_type: string}>  $available
     * @param  list<string>  $requested
     * @return list<array{field_code: string, field_name: string, field_type: string}>
     */
    private function resolveSelectedFields(array $available, array $requested): array
    {
        $wanted = [];
        foreach ($requested as $code) {
            if (is_string($code) && trim($code) !== '') {
                $wanted[trim($code)] = true;
            }
        }
        if ($wanted === []) {
            return $available;
        }

        $byCode = [];
        foreach ($available as $field) {
            $byCode[$field['field_code']] = $field;
        }
        $out = [];
        foreach (array_keys($wanted) as $code) {
            if (! isset($byCode[$code])) {
                throw new \InvalidArgumentException('字段不在输出表字段范围内：'.$code);
            }
            $out[] = $byCode[$code];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function applyLatestOrder(Builder $query, array $ctx): void
    {
        if ($this->hasOrderColumn($ctx, DashboardOutputTableResolver::ORDER_CREATED_AT)) {
            $query->orderByDesc(DashboardOutputTableResolver::ORDER_CREATED_AT);
        }
        if ($this->hasOrderColumn($ctx, DashboardOutputTableResolver::ORDER_ID)) {
            $query->orderByDesc(DashboardOutputTableResolver::ORDER_ID);
        }
    }

    /**
     * @param  array<string, mixed>  $ctx
     */
    private function hasOrderColumn(array $ctx, string $column): bool
    {
        return $column === DashboardOutputTableResolver::ORDER_CREATED_AT
            ? (bool) ($ctx['has_created_at'] ?? false)
            : (bool) ($ctx['has_id'] ?? false);
    }

    /**
     * @param  Collection<int, object>  $rawRows
     * @param  list<array{field_code: string, field_name: string, field_type: string}>  $fields
     * @return list<array<string, mixed>>
     */
    private function mapRows($rawRows, array $fields): array
    {
        $out = [];
        foreach ($rawRows as $raw) {
            $arr = (array) $raw;
            $line = [];
            foreach ($fields as $field) {
                $code = $field['field_code'];
                $line[$code] = $this->castValue($arr[$code] ?? null, $field['field_type']);
            }
            $out[] = $line;
        }

        return $out;
    }

    private function castValue(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if ($type === FieldTypeToMysql::TYPE_INTEGER && is_numeric($value)) {
            return (int) $value;
        }
        if ($type === FieldTypeToMysql::TYPE_NUMBER && is_numeric($value)) {
            return (float) $value;
        }
        if ($type === FieldTypeToMysql::TYPE_BOOLEAN) {
            return (int) $value === 1;
        }
        if (is_scalar($value)) {
            return is_bool($value) ? $value : (string) $value;
        }

        return null;
    }

    /**
     * 与 PHP trim() 默认字符集一致：空格、制表符、换行、回车、垂直制表符、NUL。
     * SQL 字符串里要保留反斜杠，正则引擎才会把 \xHH 当成对应字符。
     */
    private function distinctNormalizedTextExpression(string $wrappedColumn): string
    {
        $cast = 'CAST('.$wrappedColumn.' AS CHAR)';
        $chars = '\\\\x00\\\\x09\\\\x0A\\\\x0B\\\\x0D\\\\x20';

        return "REGEXP_REPLACE({$cast}, '^[{$chars}]+|[{$chars}]+$', '')";
    }

    private function applyDistinctKeyword(Builder $query, string $expression, string $keyword): void
    {
        $tokens = preg_split('/\s+/u', trim($keyword)) ?: [];
        foreach ($tokens as $token) {
            if (! is_string($token) || $token === '') {
                continue;
            }
            $query->whereRaw($expression.' LIKE ?', ['%'.$this->escapeLike($token).'%']);
        }
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function scalarText(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }
}
