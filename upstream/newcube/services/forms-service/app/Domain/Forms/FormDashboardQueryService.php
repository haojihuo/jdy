<?php

namespace App\Domain\Forms;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Manager;

/**
 * 仪表盘展示态专用查询：不套表单 data_scope，在 Mongo 侧完成筛选/取数窗口/展示排序/合计。
 *
 * 明细表取数约定（与前端 tableRowLimit 对齐）：
 * - 先筛选，再按创建时间 created_at（无则靠 _id）取最新 N 条主表实例；
 * - 展示用 sort_field 只对这 N 条排序，不参与取数窗口；
 * - 合计只统计这 N 条主表；子表行跟随这些主表全量带出（不做子表独立 Top N）；
 * - 固定窗口，不再无限分页（page 恒为 1，has_more 恒为 false）。
 */
class FormDashboardQueryService
{
    use Jdy2DashboardSubmitters; // jdy2-xj: RT4-10 submitters

    use Jdy2DashboardCounts; // jdy2-xj: several counts in one scan

    private const STATUS_DELETED = 'deleted';

    private const STATUS_DRAFT = 'draft';

    /** 聚合分类上限：防止无 TopN 时一次返回过多桶。 */
    private const MAX_AGGREGATE_CATEGORIES = 2000;

    /**
     * 仪表盘合计/聚合的十进制刻度。
     * 对齐数据工厂 DECIMAL(24,8)，并高于表单数字字段配置的小数位上限（6），
     * 只去掉 double 尾数，不把结果统一收成两位。
     */
    private const AGGREGATE_DECIMAL_SCALE = 8;

    /** jdy2-xj：只查这些人建的记录；null = 不限，空数组 = 一条也没有 */
    private ?array $creators = null;

    /** @param  list<int>|null  $ids */
    public function limitToCreators(?array $ids): void
    {
        $this->creators = $ids === null ? null : array_values(array_unique(array_map('intval', $ids)));
    }

    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly TenantMongoWriter $mongoWriter,
        private readonly AppObjectNames $appObjectNames,
    ) {}

    /**
     * @param  list<string>  $fieldIds
     * @param  list<string>  $summaryFieldIds
     * @param  list<array{fieldId: string, operator: string, value?: mixed}>  $filters
     * @param  array<string, string>  $fieldTypes
     * @param  list<array{
     *   container_code: string,
     *   container_field_id: string,
     *   value_keys: list<string>
     * }>  $subformSpecs
     * @return array{
     *   items: list<array<string, mixed>>,
     *   page: int,
     *   per_page: int,
     *   total: int,
     *   has_more: bool,
     *   summary: array<string, float|int|null>
     * }
     */
    public function queryTablePage(
        int $companyId,
        int $definitionId,
        int $systemId,
        array $fieldIds,
        array $summaryFieldIds,
        int $page,
        int $perPage,
        string $sortField,
        string $sortOrder,
        array $filters,
        array $fieldTypes = [],
        array $subformSpecs = [],
        array $filterGroup = []
    ): array {
        $this->assertTenantReady();

        // 明细表：per_page 表示「显示前 N 条」窗口大小，不再做翻页累加。
        $page = 1;
        $perPage = min(200, max(1, $perPage));
        $sortOrder = $sortOrder === 'asc' ? 'asc' : 'desc';
        $subformSpecs = $this->normalizeSubformSpecs($subformSpecs);
        // 非法过滤组在打开租户连接前拒绝，避免明细表先连库再失败。
        $this->readComponentFilterGroup($filterGroup);

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $instancesColl = $this->appObjectNames->mongoFormInstances($systemId);

        try {
            $def = $this->resolveDefinition($conn, $systemId, $definitionId);
            $scopeSystemId = (int) ($def->system_id ?? 0);
            $scopeColumnId = (int) ($def->column_id ?? 0);

            $match = $this->buildBaseMatch($scopeSystemId, $scopeColumnId);
            [$match, $lineMatchByContainer, $filterEmpty, $rootGroupExpression] = $this->combineComponentFilterGroup(
                $dbName,
                $systemId,
                $match,
                $filters,
                $filterGroup,
                $fieldTypes,
                $subformSpecs
            );
            if ($filterEmpty) {
                return [
                    'items' => [],
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => 0,
                    'has_more' => false,
                    'summary' => $this->emptySummary($summaryFieldIds),
                ];
            }

            // 取数序：created_at 降序；缺失 created_at 时 Mongo 降序会把 null 排后，同组再用 _id 兜底。
            $windowStages = [
                ['$sort' => ['created_at' => -1, '_id' => -1]],
                ['$limit' => $perPage],
            ];
            // 展示序：仅对窗口内 N 条生效，不参与上面的取数窗口。
            $displaySortStages = $sortField !== ''
                ? $this->buildSortStages($sortField, $sortOrder, $fieldTypes)
                : [];

            $summaryGroup = ['_id' => null];
            foreach ($summaryFieldIds as $fieldId) {
                if (! is_string($fieldId) || $fieldId === '' || str_contains($fieldId, '.')) {
                    continue;
                }
                // 与指标卡一致：按值尝试转 double；另计成功转换条数，全失败则前端不展示合计。
                $converted = [
                    '$convert' => [
                        'input' => '$root_values.'.$fieldId,
                        'to' => 'double',
                        'onError' => null,
                        'onNull' => null,
                    ],
                ];
                $summaryGroup[$fieldId] = [
                    '$sum' => [
                        '$ifNull' => [$converted, 0],
                    ],
                ];
                $summaryGroup[$fieldId.'__n'] = [
                    '$sum' => [
                        '$cond' => [
                            ['$eq' => [$converted, null]],
                            0,
                            1,
                        ],
                    ],
                ];
            }

            $itemsPipeline = array_merge(
                $windowStages,
                $displaySortStages,
                [
                    ['$project' => ['_id' => 1, 'root_values' => 1, 'created_at' => 1]],
                ]
            );

            // 合计只统计窗口内 N 条，与列表同源。
            $summaryPipeline = $summaryGroup === ['_id' => null]
                ? []
                : array_merge($windowStages, [['$group' => $summaryGroup]]);

            $pipeline = [
                ['$match' => $match],
                ['$facet' => [
                    'summary' => $summaryPipeline,
                    'items' => $itemsPipeline,
                ]],
            ];

            $agg = $this->mongoWriter->aggregate($dbName, $instancesColl, $pipeline);
            $bucket = is_array($agg[0] ?? null) ? $agg[0] : [];

            $summary = [];
            $summaryRows = is_array($bucket['summary'] ?? null) ? $bucket['summary'] : [];
            if ($summaryRows !== [] && is_array($summaryRows[0] ?? null)) {
                $summaryRow = $summaryRows[0];
                foreach ($summaryRow as $key => $value) {
                    if ($key === '_id' || ! is_string($key) || str_ends_with($key, '__n')) {
                        continue;
                    }
                    $numericCount = $summaryRow[$key.'__n'] ?? 0;
                    if (! is_numeric($numericCount) || (float) $numericCount <= 0) {
                        $summary[$key] = null;
                        continue;
                    }
                    $summary[$key] = is_numeric($value) || $value instanceof \MongoDB\BSON\Decimal128
                        ? $this->normalizeDashboardDecimal($value)
                        : null;
                }
            }
            foreach ($summaryFieldIds as $fieldId) {
                if (is_string($fieldId) && $fieldId !== '' && ! array_key_exists($fieldId, $summary)) {
                    $summary[$fieldId] = null;
                }
            }

            $items = [];
            $instanceIds = [];
            $rawItems = is_array($bucket['items'] ?? null) ? $bucket['items'] : [];
            foreach ($rawItems as $doc) {
                if (! is_array($doc)) {
                    continue;
                }
                $root = is_array($doc['root_values'] ?? null) ? $doc['root_values'] : [];
                $row = [];
                foreach ($fieldIds as $fieldId) {
                    if (is_string($fieldId) && $fieldId !== '' && ! str_contains($fieldId, '.') && array_key_exists($fieldId, $root)) {
                        $row[$fieldId] = $root[$fieldId];
                    }
                }
                $instanceId = $this->normalizeObjectIdHex($doc['_id'] ?? null);
                $instanceIds[] = $instanceId;
                if ($subformSpecs !== []) {
                    $row['__subforms'] = $this->emptySubformBuckets($subformSpecs);
                }
                $items[] = $row;
            }

            if ($rootGroupExpression !== [] && $instanceIds !== [] && $lineMatchByContainer !== []) {
                // 只检查当前主表窗口；根条件命中时，子表无需再满足组件 OR 条件。
                $rootMatches = $this->mongoWriter->aggregate($dbName, $instancesColl, [
                    ['$match' => ['$and' => [['_id' => ['$in' => array_map(static fn ($id) => new ObjectId($id), $instanceIds)]], $rootGroupExpression]]],
                    ['$project' => ['_id' => 1]],
                ]);
                foreach ($rootMatches as $rootMatch) {
                    $id = $this->normalizeObjectIdHex($rootMatch['_id'] ?? null);
                    foreach ($lineMatchByContainer as &$lineGroup) {
                        $lineGroup['any_exempt_ids'][$id] = true;
                    }
                    unset($lineGroup);
                }
            }
            if ($subformSpecs !== [] && $instanceIds !== []) {
                // 子表跟随主表窗口：只拉这 N 条主表下的行，行数不另做 Top N。
                $grouped = $this->loadSubformRowsByInstances(
                    $dbName,
                    $systemId,
                    $instanceIds,
                    $subformSpecs,
                    $lineMatchByContainer,
                    $fieldTypes
                );
                foreach ($items as $index => $row) {
                    $instanceId = $instanceIds[$index] ?? '';
                    if ($instanceId === '' || ! isset($grouped[$instanceId])) {
                        continue;
                    }
                    $items[$index]['__subforms'] = $grouped[$instanceId];
                }
            }

            // 子表合计：窗口内主表下的全部子表行（与列表一致，未对子表再截断）。
            $windowOids = [];
            foreach ($instanceIds as $hex) {
                if (is_string($hex) && strlen($hex) === 24 && ctype_xdigit($hex)) {
                    $windowOids[] = new ObjectId($hex);
                }
            }
            $windowMatch = $windowOids === []
                ? ['_id' => ['$in' => []]]
                : ['_id' => ['$in' => $windowOids]];
            $subformSummary = $this->summarizeSubformFields(
                $dbName,
                $systemId,
                $windowMatch,
                $summaryFieldIds,
                $subformSpecs,
                $lineMatchByContainer,
                $fieldTypes
            );
            foreach ($subformSummary as $key => $value) {
                $summary[$key] = $value;
            }

            $total = count($items);

            return [
                'items' => $items,
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => false,
                'summary' => $summary,
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * @param  list<array{container_code?: mixed, container_field_id?: mixed, value_keys?: mixed}>  $specs
     * @return list<array{container_code: string, container_field_id: string, value_keys: list<string>}>
     */
    private function normalizeSubformSpecs(array $specs): array
    {
        $out = [];
        $seen = [];
        foreach ($specs as $spec) {
            if (! is_array($spec)) {
                continue;
            }
            $code = isset($spec['container_code']) && is_string($spec['container_code'])
                ? trim($spec['container_code'])
                : '';
            $fieldId = isset($spec['container_field_id']) && is_string($spec['container_field_id'])
                ? trim($spec['container_field_id'])
                : '';
            if ($code === '' || $fieldId === '' || isset($seen[$code])) {
                continue;
            }
            $keys = [];
            $rawKeys = is_array($spec['value_keys'] ?? null) ? $spec['value_keys'] : [];
            foreach ($rawKeys as $key) {
                if (! is_string($key)) {
                    continue;
                }
                $key = trim($key);
                if ($key === '' || str_contains($key, '.')) {
                    continue;
                }
                $keys[] = $key;
            }
            $keys = array_values(array_unique($keys));
            if ($keys === []) {
                continue;
            }
            $seen[$code] = true;
            $out[] = [
                'container_code' => $code,
                'container_field_id' => $fieldId,
                'value_keys' => $keys,
            ];
        }

        return $out;
    }

    /**
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $specs
     * @return array<string, list<array<string, mixed>>>
     */
    private function emptySubformBuckets(array $specs): array
    {
        $out = [];
        foreach ($specs as $spec) {
            $out[$spec['container_code']] = [];
        }

        return $out;
    }

    /**
     * 加载指定主表实例下的子表行（跟随主表窗口，不做子表独立 Top N）。
     *
     * @param  list<string>  $instanceIds
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $specs
     * @param  array<string, array{spec: array{container_code: string, container_field_id: string, value_keys: list<string>}, filters: list<array{fieldId: string, operator: string, value?: mixed, value_key: string}>}>  $lineMatchByContainer
     * @param  array<string, string>  $fieldTypes
     * @return array<string, array<string, list<array<string, mixed>>>>
     */
    private function loadSubformRowsByInstances(
        string $dbName,
        int $systemId,
        array $instanceIds,
        array $specs,
        array $lineMatchByContainer = [],
        array $fieldTypes = []
    ): array {
        $oids = [];
        foreach ($instanceIds as $hex) {
            if (is_string($hex) && strlen($hex) === 24 && ctype_xdigit($hex)) {
                $oids[] = new ObjectId($hex);
            }
        }
        if ($oids === []) {
            return [];
        }

        $byFieldId = [];
        foreach ($specs as $spec) {
            $byFieldId[$spec['container_field_id']] = $spec;
        }
        $fieldIds = array_keys($byFieldId);

        $pipeline = [
            ['$match' => [
                'instance_id' => ['$in' => $oids],
                'subform_field_id' => ['$in' => $fieldIds],
            ]],
            ['$sort' => ['line_no' => 1]],
            ['$project' => [
                '_id' => 0,
                'instance_id' => 1,
                'subform_field_id' => 1,
                'values' => 1,
            ]],
        ];

        $linesColl = $this->appObjectNames->mongoFormInstanceLines($systemId);
        $lines = $this->mongoWriter->aggregate($dbName, $linesColl, $pipeline);

        $grouped = [];
        foreach ($instanceIds as $hex) {
            if ($hex === '') {
                continue;
            }
            $grouped[$hex] = $this->emptySubformBuckets($specs);
        }

        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $instanceId = $this->normalizeObjectIdHex($line['instance_id'] ?? null);
            $containerFieldId = isset($line['subform_field_id']) && is_string($line['subform_field_id'])
                ? trim($line['subform_field_id'])
                : '';
            if ($instanceId === '' || $containerFieldId === '' || ! isset($byFieldId[$containerFieldId])) {
                continue;
            }
            if (isset($lineMatchByContainer[$containerFieldId])) {
                $matchGroup = $lineMatchByContainer[$containerFieldId];
                if (! $this->subformLineMatchesFilters(
                    is_array($line['values'] ?? null) ? $line['values'] : [],
                    $matchGroup['filters'],
                    $fieldTypes,
                    $matchGroup['any_filters'] ?? [],
                    isset($matchGroup['any_exempt_ids'][$instanceId])
                )) {
                    continue;
                }
            }
            $spec = $byFieldId[$containerFieldId];
            $values = is_array($line['values'] ?? null) ? $line['values'] : [];
            $row = [];
            foreach ($spec['value_keys'] as $key) {
                if (array_key_exists($key, $values)) {
                    $row[$key] = $values[$key];
                }
            }
            if (! isset($grouped[$instanceId])) {
                $grouped[$instanceId] = $this->emptySubformBuckets($specs);
            }
            $grouped[$instanceId][$spec['container_code']][] = $row;
        }

        return $grouped;
    }

    private function normalizeObjectIdHex(mixed $raw): string
    {
        if (is_string($raw) && strlen($raw) === 24 && ctype_xdigit($raw)) {
            return strtolower($raw);
        }
        if (is_array($raw) && isset($raw['$oid']) && is_string($raw['$oid'])) {
            $hex = $raw['$oid'];
            if (strlen($hex) === 24 && ctype_xdigit($hex)) {
                return strtolower($hex);
            }
        }

        return '';
    }

    /**
     * @param  list<string>  $fieldIds
     * @param  list<array{fieldId: string, operator: string, value?: mixed}>  $filters
     * @param  array<string, string>  $fieldTypes
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @return list<array<string, string>>
     */
    public function queryFieldDistinctRows(
        int $companyId,
        int $definitionId,
        int $systemId,
        array $fieldIds,
        int $limitPerField = 500,
        array $subformSpecs = [],
        array $filters = [],
        array $fieldTypes = [],
        int $skip = 0,
        string $keyword = ''
    ): array {
        $this->assertTenantReady();

        // 对外每页最多 500；允许多取 1 条，供调用方判断 has_more。
        $limitPerField = min(501, max(1, $limitPerField));
        $skip = max(0, $skip);
        $keyword = trim($keyword);
        $fieldIds = array_values(array_unique(array_filter(
            $fieldIds,
            static fn ($id) => is_string($id) && $id !== ''
        )));
        if ($fieldIds === []) {
            return [];
        }
        $subformSpecs = $this->normalizeSubformSpecs($subformSpecs);
        $specsByCode = [];
        foreach ($subformSpecs as $spec) {
            $specsByCode[$spec['container_code']] = $spec;
        }

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $instancesColl = $this->appObjectNames->mongoFormInstances($systemId);
        $linesColl = $this->appObjectNames->mongoFormInstanceLines($systemId);

        try {
            $def = $this->resolveDefinition($conn, $systemId, $definitionId);
            $scopeSystemId = (int) ($def->system_id ?? 0);
            $scopeColumnId = (int) ($def->column_id ?? 0);
            $match = $this->buildBaseMatch($scopeSystemId, $scopeColumnId);
            [$match, $lineMatchByContainer, $filterEmpty] = $this->applyDashboardFilters(
                $dbName,
                $systemId,
                $match,
                $filters,
                $fieldTypes,
                $subformSpecs
            );
            if ($filterEmpty) {
                return [];
            }

            $instanceOids = $this->collectInstanceObjectIds($dbName, $instancesColl, $match);

            $rows = [];
            $seen = [];
            foreach ($fieldIds as $fieldId) {
                if (str_contains($fieldId, '.')) {
                    [$containerCode, $valueKey] = array_pad(explode('.', $fieldId, 2), 2, '');
                    $spec = $specsByCode[$containerCode] ?? null;
                    if ($spec === null || $valueKey === '') {
                        continue;
                    }
                    if ($instanceOids === []) {
                        continue;
                    }
                    $lineMatch = [
                        'subform_field_id' => $spec['container_field_id'],
                        'instance_id' => ['$in' => $instanceOids],
                        'values.'.$valueKey => ['$exists' => true, '$nin' => [null, '']],
                    ];
                    $lineFilterParts = [];
                    $lineGroup = $lineMatchByContainer[$spec['container_field_id']] ?? null;
                    if (is_array($lineGroup)) {
                        foreach ($lineGroup['filters'] as $filter) {
                            $operator = $filter['operator'] ?? '';
                            if ($operator === 'not_empty') {
                                $operator = 'is_not_empty';
                            }
                            $vk = $filter['value_key'] ?? '';
                            if ($vk === '' || $operator === '') {
                                continue;
                            }
                            $dotted = is_string($filter['fieldId'] ?? null)
                                ? $filter['fieldId']
                                : ($spec['container_code'].'.'.$vk);
                            $condition = $this->buildSingleFilterCondition(
                                $vk,
                                $operator,
                                $filter['value'] ?? null,
                                $fieldTypes[$dotted] ?? ($fieldTypes[$vk] ?? 'text'),
                                'values.',
                                (string) ($filter['match'] ?? '')
                            );
                            if ($condition !== []) {
                                $lineFilterParts[] = $condition;
                            }
                        }
                    }
                    $pipeline = [
                        ['$match' => $lineFilterParts === []
                            ? $lineMatch
                            : ['$and' => array_merge([$lineMatch], $lineFilterParts)]],
                        ['$project' => ['v' => '$values.'.$valueKey]],
                    ];
                    $pipeline = array_merge($pipeline, $this->distinctValueStages($limitPerField, $skip, $keyword));
                    $values = $this->mongoWriter->aggregate($dbName, $linesColl, $pipeline);
                } else {
                    $pipeline = array_merge(
                        [['$match' => $match], ['$project' => ['v' => '$root_values.'.$fieldId]]],
                        $this->distinctValueStages($limitPerField, $skip, $keyword)
                    );
                    $values = $this->mongoWriter->aggregate($dbName, $instancesColl, $pipeline);
                }

                foreach ($values as $item) {
                    if (! is_array($item)) {
                        continue;
                    }
                    $text = trim((string) ($item['_id'] ?? ''));
                    if ($text === '') {
                        continue;
                    }
                    $dedupe = $fieldId.'|'.$text;
                    if (isset($seen[$dedupe])) {
                        continue;
                    }
                    $seen[$dedupe] = true;
                    $rows[] = [$fieldId => $text];
                }
            }

            return $rows;
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * 仪表盘通用聚合：先筛选，再按 0/1/2 个维度分组计算指标，返回少量分类结果。
     *
     * @param  list<array{fieldId: string, operator: string, value?: mixed}>  $filters
     * @param  array<string, string>  $fieldTypes
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @param  list<array{fieldId: string, dateGranularity?: string, dateFormat?: string}>  $dimensions
     * @param  list<array{fieldId: string, aggregation: string, name?: string}>  $metrics
     * @param  array<string, mixed>  $comparison
     * @return array{
     *   categories: list<string>,
     *   periods: list<array{key: string, label: string, period_start: string}>,
     *   series: list<array<string, mixed>>,
     *   totals: array<string, float|int>,
     *   comparison: array{mode: string, time_field: string, granularity: string, display: string}
     * }
     */
    public function queryAggregate(
        int $companyId,
        int $definitionId,
        int $systemId,
        array $filters,
        array $fieldTypes,
        array $subformSpecs,
        array $dimensions,
        array $metrics,
        string $sort = 'metric_desc',
        int $limit = 0,
        array $comparison = [],
        array $filterGroup = []
    ): array {
        $this->assertTenantReady();

        $subformSpecs = $this->normalizeSubformSpecs($subformSpecs);
        $dimensions = $this->normalizeAggregateDimensions($dimensions);
        $metrics = $this->normalizeAggregateMetrics($metrics);
        if ($metrics === []) {
            throw new \InvalidArgumentException('metrics is required');
        }
        $limit = $limit > 0 ? min(self::MAX_AGGREGATE_CATEGORIES, $limit) : 0;
        $sort = $this->normalizeAggregateSort($sort);
        $comparison = $this->resolveAggregateComparison($comparison, $dimensions, $fieldTypes);

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $instancesColl = $this->appObjectNames->mongoFormInstances($systemId);
        $linesColl = $this->appObjectNames->mongoFormInstanceLines($systemId);

        try {
            $def = $this->resolveDefinition($conn, $systemId, $definitionId);
            $systemNo = (int) ($def->system_id ?? 0);
            $columnNo = (int) ($def->column_id ?? 0);
            [$match, $lineMatchByContainer, $filterEmpty] = $this->applyDashboardFilterGroup(
                $dbName,
                $systemId,
                $this->buildBaseMatch($systemNo, $columnNo),
                $filters,
                $filterGroup,
                $fieldTypes,
                $subformSpecs
            );
            if ($filterEmpty) {
                return $this->emptyAggregateResult($metrics, $comparison);
            }

            $compareActive = DashboardAggregateComparison::isActive($comparison);
            [$displayRows, $totals] = $this->loadAggregateRowsAndTotals(
                $dbName,
                $instancesColl,
                $linesColl,
                $match,
                $lineMatchByContainer,
                $fieldTypes,
                $dimensions,
                $metrics,
                $subformSpecs,
                $comparison,
                $compareActive ? '' : $sort,
                $compareActive ? 0 : $limit
            );

            if (! $compareActive) {
                return $this->packAggregateResult($displayRows, $metrics, $totals, $comparison);
            }

            $expanded = DashboardAggregateComparison::expandFilters(
                $filters,
                'fieldId',
                $comparison['time_field'],
                $comparison['mode'],
                $comparison['granularity']
            );
            $expandedGroup = DashboardAggregateComparison::expandFilterGroup(
                $filterGroup,
                'fieldId',
                $comparison['time_field'],
                $comparison['mode'],
                $comparison['granularity']
            );
            $lookupRows = $displayRows;
            if ($expanded !== $filters || $expandedGroup !== $filterGroup) {
                [$lookupMatch, $lookupLineMatch, $lookupEmpty] = $this->applyDashboardFilterGroup(
                    $dbName,
                    $systemId,
                    $this->buildBaseMatch($systemNo, $columnNo),
                    $expanded,
                    is_array($expandedGroup) ? $expandedGroup : [],
                    $fieldTypes,
                    $subformSpecs
                );
                $lookupRows = [];
                if (! $lookupEmpty) {
                    [$lookupRows] = $this->loadAggregateRowsAndTotals(
                        $dbName,
                        $instancesColl,
                        $linesColl,
                        $lookupMatch,
                        $lookupLineMatch,
                        $fieldTypes,
                        $dimensions,
                        $metrics,
                        $subformSpecs,
                        $comparison,
                        '',
                        0
                    );
                }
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
                'comparison' => $comparison,
            ];
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * @param  list<string>  $summaryFieldIds
     * @return array<string, null>
     */
    private function emptySummary(array $summaryFieldIds): array
    {
        $summary = [];
        foreach ($summaryFieldIds as $fieldId) {
            if (is_string($fieldId) && $fieldId !== '') {
                $summary[$fieldId] = null;
            }
        }

        return $summary;
    }

    /**
     * 明细表合计：对 containerCode.childCode 从子表行集合汇总（与主表合计同一过滤范围）。
     *
     * @param  list<string>  $summaryFieldIds
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @param  array<string, array{spec: array{container_code: string, container_field_id: string, value_keys: list<string>}, filters: list<array{fieldId: string, operator: string, value?: mixed, value_key: string}>}>  $lineMatchByContainer
     * @param  array<string, string>  $fieldTypes
     * @return array<string, float|int|null>
     */
    private function summarizeSubformFields(
        string $dbName,
        int $systemId,
        array $match,
        array $summaryFieldIds,
        array $subformSpecs,
        array $lineMatchByContainer,
        array $fieldTypes
    ): array {
        $specsByCode = [];
        foreach ($subformSpecs as $spec) {
            $specsByCode[$spec['container_code']] = $spec;
        }

        /** @var list<array{key: string, container_code: string, value_key: string, container_field_id: string}> $targets */
        $targets = [];
        $containerFieldIds = [];
        foreach ($summaryFieldIds as $fieldId) {
            if (! is_string($fieldId) || $fieldId === '' || ! str_contains($fieldId, '.')) {
                continue;
            }
            [$containerCode, $valueKey] = array_pad(explode('.', $fieldId, 2), 2, '');
            $containerCode = trim($containerCode);
            $valueKey = trim($valueKey);
            if ($containerCode === '' || $valueKey === '' || ! isset($specsByCode[$containerCode])) {
                continue;
            }
            $spec = $specsByCode[$containerCode];
            if (! in_array($valueKey, $spec['value_keys'], true)) {
                continue;
            }
            $targets[] = [
                'key' => $containerCode.'.'.$valueKey,
                'container_code' => $containerCode,
                'value_key' => $valueKey,
                'container_field_id' => $spec['container_field_id'],
            ];
            $containerFieldIds[$spec['container_field_id']] = true;
        }
        if ($targets === []) {
            return [];
        }

        $instancesColl = $this->appObjectNames->mongoFormInstances($systemId);
        $idDocs = $this->mongoWriter->aggregate($dbName, $instancesColl, [
            ['$match' => $match],
            ['$project' => ['_id' => 1]],
        ]);
        $oids = [];
        foreach ($idDocs as $doc) {
            if (! is_array($doc)) {
                continue;
            }
            $hex = $this->normalizeObjectIdHex($doc['_id'] ?? null);
            if ($hex !== '') {
                $oids[] = new ObjectId($hex);
            }
        }
        if ($oids === []) {
            $empty = [];
            foreach ($targets as $target) {
                $empty[$target['key']] = null;
            }

            return $empty;
        }

        $sums = [];
        $counts = [];
        foreach ($targets as $target) {
            $sums[$target['key']] = 0.0;
            $counts[$target['key']] = 0;
        }

        $byFieldId = [];
        foreach ($targets as $target) {
            $byFieldId[$target['container_field_id']][] = $target;
        }

        $linesColl = $this->appObjectNames->mongoFormInstanceLines($systemId);
        // 分批，避免 $in 过大
        foreach (array_chunk($oids, 500) as $oidChunk) {
            $pipeline = [
                ['$match' => [
                    'instance_id' => ['$in' => $oidChunk],
                    'subform_field_id' => ['$in' => array_keys($containerFieldIds)],
                ]],
                ['$project' => [
                    '_id' => 0,
                    'subform_field_id' => 1,
                    'instance_id' => 1,
                    'values' => 1,
                ]],
            ];
            $lines = $this->mongoWriter->aggregate($dbName, $linesColl, $pipeline);
            foreach ($lines as $line) {
                if (! is_array($line)) {
                    continue;
                }
                $containerFieldId = isset($line['subform_field_id']) && is_string($line['subform_field_id'])
                    ? trim($line['subform_field_id'])
                    : '';
                if ($containerFieldId === '' || ! isset($byFieldId[$containerFieldId])) {
                    continue;
                }
                if (isset($lineMatchByContainer[$containerFieldId])) {
                    $matchGroup = $lineMatchByContainer[$containerFieldId];
                    if (! $this->subformLineMatchesFilters(
                        is_array($line['values'] ?? null) ? $line['values'] : [],
                        $matchGroup['filters'],
                        $fieldTypes,
                        $matchGroup['any_filters'] ?? [],
                        isset($matchGroup['any_exempt_ids'][$this->normalizeObjectIdHex($line['instance_id'] ?? null)])
                    )) {
                        continue;
                    }
                }
                $values = is_array($line['values'] ?? null) ? $line['values'] : [];
                foreach ($byFieldId[$containerFieldId] as $target) {
                    $raw = $values[$target['value_key']] ?? null;
                    $n = $this->parseDashboardNumber($raw);
                    if ($n === null) {
                        continue;
                    }
                    $sums[$target['key']] += $n;
                    $counts[$target['key']] += 1;
                }
            }
        }

        $out = [];
        foreach ($targets as $target) {
            $key = $target['key'];
            $out[$key] = ($counts[$key] ?? 0) > 0
                ? $this->normalizeDashboardDecimal($sums[$key])
                : null;
        }

        return $out;
    }

    /**
     * 与前端 parseDashboardNumber 对齐：数字或可解析的数字字符串。
     */
    private function parseDashboardNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $n = (float) $value;

            return is_finite($n) ? $n : null;
        }
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        if ($trimmed === '' || ! is_numeric($trimmed)) {
            return null;
        }
        $n = (float) $trimmed;

        return is_finite($n) ? $n : null;
    }

    /**
     * 区间筛选专用解析。十进制和科学计数法，排除 NaN、无穷、溢出和进制写法。
     * 不替换汇总使用的 parseDashboardNumber。
     */
    private function parseFilterNumber(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value) ? (float) $value : null;
        }
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value, " \t\r\n");
        if ($trimmed === '' || preg_match('/^[+-]?(?:\d+(?:\.\d*)?|\.\d+)(?:[eE][+-]?\d+)?$/', $trimmed) !== 1) {
            return null;
        }
        $number = (float) $trimmed;

        return is_finite($number) ? $number : null;
    }

    /** 组件 OR 组与页面筛选、实例范围取交集，不单独放宽可见数据。 */
    private function applyComponentAnyFilters(
        string $dbName, int $systemId, array $match, array $filters,
        array $fieldTypes, array $subformSpecs, array $lineGroups
    ): array {
        [$rootFilters, $subformFilters] = $this->partitionFilters($filters);
        $rootParts = [];
        foreach ($rootFilters as $filter) {
            $part = $this->buildSingleFilterCondition($filter['fieldId'], $filter['operator'], $filter['value'] ?? null, $fieldTypes[$filter['fieldId']] ?? 'text', 'root_values.', (string) ($filter['match'] ?? ''));
            if ($part !== []) {
                $rootParts[] = $part;
            }
        }
        $rootExpression = $rootParts === [] ? [] : ['$or' => $rootParts];
        $branches = $rootExpression === [] ? [] : [$rootExpression];
        $groups = $this->groupSubformFilters($subformFilters, $subformSpecs);
        if (array_sum(array_map(static fn ($group) => count($group['filters']), $groups)) !== count($subformFilters)) {
            throw new \InvalidArgumentException('subform filter fields require matching subform_specs');
        }
        $idsByContainer = [];
        foreach ($groups as $group) {
            $containerId = $group['spec']['container_field_id'];
            $ids = $this->findInstanceIdsMatchingSubformFilters(
                $dbName, $systemId, $group['spec'], $group['filters'], $fieldTypes,
                'any', $lineGroups[$containerId]['filters'] ?? []
            );
            $idsByContainer[$containerId] = $ids;
            $branches[] = ['_id' => ['$in' => array_map(static fn ($id) => new ObjectId($id), $ids)]];
            $lineGroups[$containerId] ??= ['spec' => $group['spec'], 'filters' => []];
            $lineGroups[$containerId]['any_filters'] = $group['filters'];
        }
        foreach ($idsByContainer as $containerId => $ids) {
            foreach ($idsByContainer as $otherId => $otherIds) {
                if ($containerId !== $otherId) {
                    $lineGroups[$containerId]['any_exempt_ids'] = ($lineGroups[$containerId]['any_exempt_ids'] ?? []) + array_fill_keys($otherIds, true);
                }
            }
        }

        return [$branches === [] ? $match : ['$and' => [$match, ['$or' => $branches]]], $lineGroups, $rootExpression];
    }

    /**
     * @param  array<string, mixed>  $filterGroup
     * @return array{0: string, 1: list<array<string, mixed>>}
     */
    private function readComponentFilterGroup(array $filterGroup): array
    {
        $groupFilters = $filterGroup['filters'] ?? [];
        $groupMode = $filterGroup['match_mode'] ?? 'all';
        if (! in_array($groupMode, ['all', 'any'], true) || ! is_array($groupFilters)) {
            throw new \InvalidArgumentException('invalid filter group');
        }

        return [$groupMode, $groupFilters];
    }

    /**
     * 页面筛选与组件过滤组同时生效：所有按 AND 并入，任一作为 OR 组与页面筛选、实例范围取交集。
     * 不处理明细表取数窗口，也不做聚合对比期的子表豁免。
     *
     * @param  array<string, mixed>  $baseMatch
     * @param  list<array{fieldId: string, operator: string, value?: mixed}>  $filters
     * @param  array<string, mixed>  $filterGroup
     * @param  array<string, string>  $fieldTypes
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool, 3: array<string, mixed>}
     */
    private function combineComponentFilterGroup(
        string $dbName,
        int $systemId,
        array $baseMatch,
        array $filters,
        array $filterGroup,
        array $fieldTypes,
        array $subformSpecs
    ): array {
        [$groupMode, $groupFilters] = $this->readComponentFilterGroup($filterGroup);
        [$match, $lineMatch, $empty] = $this->applyDashboardFilters(
            $dbName,
            $systemId,
            $baseMatch,
            $groupMode === 'all' ? array_merge($filters, $groupFilters) : $filters,
            $fieldTypes,
            $subformSpecs
        );
        $rootExpression = [];
        if (! $empty && $groupMode === 'any' && $groupFilters !== []) {
            [$match, $lineMatch, $rootExpression] = $this->applyComponentAnyFilters(
                $dbName,
                $systemId,
                $match,
                $groupFilters,
                $fieldTypes,
                $subformSpecs,
                $lineMatch
            );
        }

        return [$match, $lineMatch, $empty, $rootExpression];
    }

    /**
     * 页面筛选与组件过滤组同时生效，并补上聚合查询需要的子表 OR 豁免。
     *
     * @param  array<string, mixed>  $baseMatch
     * @param  list<array{fieldId: string, operator: string, value?: mixed}>  $filters
     * @param  array<string, mixed>  $filterGroup
     * @param  array<string, string>  $fieldTypes
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool}
     */
    private function applyDashboardFilterGroup(
        string $dbName,
        int $systemId,
        array $baseMatch,
        array $filters,
        array $filterGroup,
        array $fieldTypes,
        array $subformSpecs
    ): array {
        [$match, $lineMatch, $empty, $rootExpression] = $this->combineComponentFilterGroup(
            $dbName,
            $systemId,
            $baseMatch,
            $filters,
            $filterGroup,
            $fieldTypes,
            $subformSpecs
        );
        if (! $empty && $rootExpression !== [] && $lineMatch !== []) {
            $lineMatch = $this->markAggregateOrRootExemptions(
                $dbName,
                $systemId,
                $match,
                $rootExpression,
                $lineMatch
            );
        }

        return [$match, $lineMatch, $empty];
    }

    /**
     * 主表条件已经命中时，子表行不再要求满足组件 OR。
     *
     * @param  array<string, mixed>  $match
     * @param  array<string, mixed>  $rootExpression
     * @param  array<string, mixed>  $lineMatch
     * @return array<string, mixed>
     */
    private function markAggregateOrRootExemptions(
        string $dbName,
        int $systemId,
        array $match,
        array $rootExpression,
        array $lineMatch
    ): array {
        $docs = $this->mongoWriter->aggregate($dbName, $this->appObjectNames->mongoFormInstances($systemId), [
            ['$match' => ['$and' => [$match, $rootExpression]]],
            ['$project' => ['_id' => 1]],
        ]);
        foreach ($docs as $doc) {
            if (! is_array($doc)) {
                continue;
            }
            $id = $this->normalizeObjectIdHex($doc['_id'] ?? null);
            if ($id === '') {
                continue;
            }
            foreach ($lineMatch as &$lineGroup) {
                if (is_array($lineGroup)) {
                    $lineGroup['any_exempt_ids'][$id] = true;
                }
            }
            unset($lineGroup);
        }

        return $lineMatch;
    }

    /**
     * 把仪表盘 filters 应用到实例 $match：根字段直接 AND，子表字段先求实例交集。
     *
     * @param  list<array{fieldId: string, operator: string, value?: mixed}>  $filters
     * @param  array<string, string>  $fieldTypes
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @return array{0: array<string, mixed>, 1: array<string, mixed>, 2: bool} match, lineMatchByContainer, empty
     */
    private function applyDashboardFilters(
        string $dbName,
        int $systemId,
        array $match,
        array $filters,
        array $fieldTypes,
        array $subformSpecs
    ): array {
        [$rootFilters, $subformFilters] = $this->partitionFilters($filters);
        $filterExpr = $this->buildFilterExpression($rootFilters, $fieldTypes);
        if ($filterExpr !== []) {
            $match = ['$and' => [$match, $filterExpr]];
        }

        $lineMatchByContainer = [];
        if ($subformFilters === []) {
            return [$match, $lineMatchByContainer, false];
        }

        $groupedSubformFilters = $this->groupSubformFilters($subformFilters, $subformSpecs);
        if ($groupedSubformFilters === []) {
            throw new \InvalidArgumentException('subform filter fields require matching subform_specs');
        }
        $instanceIdSets = [];
        foreach ($groupedSubformFilters as $group) {
            $ids = $this->findInstanceIdsMatchingSubformFilters(
                $dbName,
                $systemId,
                $group['spec'],
                $group['filters'],
                $fieldTypes
            );
            $instanceIdSets[] = $ids;
            $lineMatchByContainer[$group['spec']['container_field_id']] = [
                'spec' => $group['spec'],
                'filters' => $group['filters'],
            ];
        }
        $allowedInstanceIds = $this->intersectHexIdSets($instanceIdSets);
        if ($allowedInstanceIds === []) {
            return [$match, $lineMatchByContainer, true];
        }
        $oids = [];
        foreach ($allowedInstanceIds as $hex) {
            $oids[] = new ObjectId($hex);
        }

        return [['$and' => [$match, ['_id' => ['$in' => $oids]]]], $lineMatchByContainer, false];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function distinctValueStages(int $limitPerField, int $skip = 0, string $keyword = ''): array
    {
        $stages = [
            ['$addFields' => [
                'v' => [
                    '$cond' => [
                        ['$isArray' => '$v'],
                        '$v',
                        ['$cond' => [
                            ['$in' => ['$v', [null, '']]],
                            [],
                            ['$v'],
                        ]],
                    ],
                ],
            ]],
            ['$unwind' => ['path' => '$v', 'preserveNullAndEmptyArrays' => false]],
            // 先去掉首尾空白再去重，避免“一班”和“ 一班”在分页之后被合并。
            ['$addFields' => [
                'text' => [
                    '$trim' => [
                        'input' => [
                            '$convert' => [
                                'input' => $this->displayValueExpr('v'),
                                'to' => 'string',
                                'onError' => '',
                                'onNull' => '',
                            ],
                        ],
                    ],
                ],
            ]],
            ['$match' => ['text' => ['$nin' => [null, '']]]],
            ['$group' => ['_id' => '$text']],
        ];
        $tokens = preg_split('/\s+/u', trim($keyword)) ?: [];
        $keywordMatch = [];
        foreach ($tokens as $token) {
            if (! is_string($token) || $token === '') {
                continue;
            }
            $keywordMatch[] = [
                '_id' => ['$regex' => preg_quote($token, '/'), '$options' => 'i'],
            ];
        }
        if ($keywordMatch !== []) {
            $stages[] = ['$match' => count($keywordMatch) === 1 ? $keywordMatch[0] : ['$and' => $keywordMatch]];
        }
        $stages[] = ['$sort' => ['_id' => 1]];
        if ($skip > 0) {
            $stages[] = ['$skip' => $skip];
        }
        $stages[] = ['$limit' => $limitPerField];

        return $stages;
    }

    /**
     * @return list<ObjectId>
     */
    private function collectInstanceObjectIds(string $dbName, string $instancesColl, array $match): array
    {
        $idDocs = $this->mongoWriter->aggregate($dbName, $instancesColl, [
            ['$match' => $match],
            ['$project' => ['_id' => 1]],
        ]);
        $oids = [];
        foreach ($idDocs as $doc) {
            if (! is_array($doc)) {
                continue;
            }
            $hex = $this->normalizeObjectIdHex($doc['_id'] ?? null);
            if ($hex !== '') {
                $oids[] = new ObjectId($hex);
            }
        }

        return $oids;
    }

    /**
     * @param  list<array{fieldId?: mixed, dateGranularity?: mixed, dateFormat?: mixed}>  $dimensions
     * @return list<array{fieldId: string, dateGranularity: string, dateFormat: string}>
     */
    private function normalizeAggregateDimensions(array $dimensions): array
    {
        $out = [];
        foreach ($dimensions as $dimension) {
            if (! is_array($dimension)) {
                continue;
            }
            $fieldId = isset($dimension['fieldId']) && is_string($dimension['fieldId'])
                ? trim($dimension['fieldId'])
                : '';
            if ($fieldId === '') {
                continue;
            }
            $granularity = isset($dimension['dateGranularity']) && is_string($dimension['dateGranularity'])
                ? trim($dimension['dateGranularity'])
                : 'year_month';
            $format = isset($dimension['dateFormat']) && is_string($dimension['dateFormat'])
                ? trim($dimension['dateFormat'])
                : '';
            $out[] = [
                'fieldId' => $fieldId,
                'dateGranularity' => $granularity,
                'dateFormat' => $format,
            ];
            if (count($out) >= 2) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  list<array{fieldId?: mixed, aggregation?: mixed, name?: mixed}>  $metrics
     * @return list<array{fieldId: string, aggregation: string, name: string}>
     */
    private function normalizeAggregateMetrics(array $metrics): array
    {
        $allowed = ['sum', 'avg', 'count', 'distinct_count', 'min', 'max'];
        $out = [];
        foreach ($metrics as $metric) {
            if (! is_array($metric)) {
                continue;
            }
            $fieldId = isset($metric['fieldId']) && is_string($metric['fieldId'])
                ? trim($metric['fieldId'])
                : '';
            if ($fieldId === '') {
                continue;
            }
            $aggregation = isset($metric['aggregation']) && is_string($metric['aggregation'])
                ? trim($metric['aggregation'])
                : 'sum';
            if (! in_array($aggregation, $allowed, true)) {
                $aggregation = 'sum';
            }
            $name = isset($metric['name']) && is_string($metric['name'])
                ? trim($metric['name'])
                : '';
            $out[] = [
                'fieldId' => $fieldId,
                'aggregation' => $aggregation,
                'name' => $name !== '' ? $name : $fieldId,
            ];
        }

        return $out;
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
     * @param  list<array{fieldId: string, aggregation: string, name: string}>  $metrics
     * @param  array{mode: string, time_field: string, granularity: string, display: string}|null  $comparison
     * @return array{categories: list<string>, periods: list<array{key: string, label: string, period_start: string}>, series: list<array<string, mixed>>, totals: array<string, float|int>, comparison: array{mode: string, time_field: string, granularity: string, display: string}}
     */
    private function emptyAggregateResult(array $metrics, ?array $comparison = null): array
    {
        $series = [];
        $totals = [];
        foreach ($metrics as $metric) {
            $series[] = [
                'fieldId' => $metric['fieldId'],
                'name' => $metric['name'],
                'aggregation' => $metric['aggregation'],
                'values' => [],
            ];
            $totals[$metric['fieldId']] = 0;
        }
        $comparison = $comparison ?? [
            'mode' => DashboardAggregateComparison::MODE_NONE,
            'time_field' => '',
            'granularity' => 'year_month',
            'display' => 'series',
        ];

        return [
            'categories' => [],
            'periods' => [],
            'series' => $series,
            'totals' => $totals,
            'comparison' => $comparison,
        ];
    }

    /**
     * @param  array<string, mixed>  $comparison
     * @param  list<array{fieldId: string, dateGranularity: string, dateFormat: string}>  $dimensions
     * @param  array<string, string>  $fieldTypes
     * @return array{mode: string, time_field: string, granularity: string, display: string}
     */
    private function resolveAggregateComparison(array $comparison, array $dimensions, array $fieldTypes): array
    {
        $comparison = DashboardAggregateComparison::normalize($comparison);
        if (! DashboardAggregateComparison::isActive($comparison)) {
            return $comparison;
        }
        foreach ($dimensions as $dimension) {
            if ($dimension['fieldId'] !== $comparison['time_field']) {
                continue;
            }
            if (! $this->isDashboardDateType($fieldTypes[$dimension['fieldId']] ?? '')) {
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

    private function isDashboardDateType(string $fieldType): bool
    {
        return in_array($fieldType, ['date', 'datetime', 'dateRange', 'date_range', 'date_time', 'time'], true);
    }

    /**
     * @param  array<string, mixed>  $match
     * @param  array<string, mixed>  $lineMatchByContainer
     * @param  array{container_code: string, container_field_id: string}|null  $expandSpec
     * @param  array<string, string>  $fieldTypes
     * @param  list<array{fieldId: string, dateGranularity: string, dateFormat: string}>  $dimensions
     * @param  list<array{fieldId: string, aggregation: string, name: string}>  $metrics
     * @param  array{mode: string, time_field: string, granularity: string, display: string}  $comparison
     * @return list<array{label: string, base: string, period_key: string, values: list<float|int>}>
     */
    /**
     * 主表指标和每个子表指标分开聚合，再按完整维度键合并。
     * 主表数值不随子行重复；不同子表不会交叉展开。
     *
     * @param  array<string, mixed>  $match
     * @param  array<string, mixed>  $lineMatchByContainer
     * @param  array<string, string>  $fieldTypes
     * @param  list<array{fieldId: string, dateGranularity: string, dateFormat: string}>  $dimensions
     * @param  list<array{fieldId: string, aggregation: string, name: string}>  $metrics
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @param  array{mode: string, time_field: string, granularity: string, display: string}  $comparison
     * @return array{0: list<array{label: string, base: string, period_key: string, parts: list<mixed>, values: list<float|int|null>}>, 1: array<string, float|int|null>}
     */
    private function loadAggregateRowsAndTotals(
        string $dbName,
        string $instancesColl,
        string $linesColl,
        array $match,
        array $lineMatchByContainer,
        array $fieldTypes,
        array $dimensions,
        array $metrics,
        array $subformSpecs,
        array $comparison,
        string $sort,
        int $limit
    ): array {
        $grains = $this->partitionAggregateGrains($dimensions, $metrics, $subformSpecs);
        $compareActive = DashboardAggregateComparison::isActive($comparison);
        if (count($grains) === 1 && ! $grains[0]['once']) {
            $expandSpec = $grains[0]['expand'];
            $rows = $this->fetchAggregateGroups(
                $dbName,
                $instancesColl,
                $linesColl,
                $match,
                $lineMatchByContainer,
                $expandSpec,
                $fieldTypes,
                $dimensions,
                $metrics,
                $comparison,
                $compareActive ? '' : $sort,
                $compareActive ? 0 : $limit
            );
            $totals = $this->fetchAggregateTotals(
                $dbName,
                $instancesColl,
                $linesColl,
                $match,
                $lineMatchByContainer,
                $expandSpec,
                $fieldTypes,
                $metrics
            );

            return [$rows, $this->totalsByMetricField($metrics, $totals)];
        }

        $merged = [];
        $totals = array_fill(0, count($metrics), null);
        foreach ($grains as $grain) {
            $subset = [];
            foreach ($grain['indexes'] as $index) {
                $subset[] = $metrics[$index];
            }
            $rows = $this->fetchAggregateGroups(
                $dbName,
                $instancesColl,
                $linesColl,
                $match,
                $lineMatchByContainer,
                $grain['expand'],
                $fieldTypes,
                $dimensions,
                $subset,
                $comparison,
                '',
                0,
                $grain['once'],
                ! $compareActive && $limit > 0
            );
            $grainTotals = $this->fetchAggregateTotals(
                $dbName,
                $instancesColl,
                $linesColl,
                $match,
                $lineMatchByContainer,
                $grain['once'] ? null : $grain['expand'],
                $fieldTypes,
                $subset
            );
            foreach ($grain['indexes'] as $local => $global) {
                $totals[$global] = array_key_exists($local, $grainTotals)
                    ? $grainTotals[$local]
                    : $this->missingGrainValue($metrics[$global]['aggregation']);
            }
            $merged[] = ['indexes' => $grain['indexes'], 'rows' => $rows];
        }
        $rows = $this->mergeAggregateGrainRows($merged, $metrics);
        if (! $compareActive) {
            $rows = $this->sortAndLimitAggregateRows($rows, $sort, $limit);
        }

        return [$rows, $this->totalsByMetricField($metrics, $totals)];
    }

    /**
     * @param  list<array{fieldId: string, dateGranularity: string, dateFormat: string}>  $dimensions
     * @param  list<array{fieldId: string, aggregation: string, name: string}>  $metrics
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @return list<array{expand: array{container_code: string, container_field_id: string}|null, once: bool, indexes: list<int>}>
     */
    private function partitionAggregateGrains(array $dimensions, array $metrics, array $subformSpecs): array
    {
        $specByCode = [];
        foreach ($subformSpecs as $spec) {
            $specByCode[$spec['container_code']] = [
                'container_code' => $spec['container_code'],
                'container_field_id' => $spec['container_field_id'],
            ];
        }
        $dimensionCodes = [];
        foreach ($dimensions as $dimension) {
            $code = $this->subformContainerCode($dimension['fieldId']);
            if ($code !== null) {
                $dimensionCodes[$code] = true;
            }
        }
        $groups = [];
        foreach ($metrics as $index => $metric) {
            $code = $this->subformContainerCode($metric['fieldId']) ?? '';
            $groups[$code][] = $index;
        }
        $grains = [];
        foreach ($groups as $code => $indexes) {
            if ($code === '') {
                $expand = null;
                $once = false;
                if (count($dimensionCodes) === 1) {
                    $dimensionCode = array_key_first($dimensionCodes);
                    $expand = $this->requireSubformExpandSpec($specByCode, (string) $dimensionCode);
                    $once = true;
                }
                $grains[] = ['expand' => $expand, 'once' => $once, 'indexes' => $indexes];
                continue;
            }
            $grains[] = [
                'expand' => $this->requireSubformExpandSpec($specByCode, (string) $code),
                'once' => false,
                'indexes' => $indexes,
            ];
        }

        return $grains;
    }

    private function subformContainerCode(string $fieldId): ?string
    {
        if (! str_contains($fieldId, '.')) {
            return null;
        }
        $code = trim(explode('.', $fieldId, 2)[0]);

        return $code !== '' ? $code : null;
    }

    /**
     * @param  array<string, array{container_code: string, container_field_id: string}>  $specByCode
     * @return array{container_code: string, container_field_id: string}
     */
    private function requireSubformExpandSpec(array $specByCode, string $containerCode): array
    {
        if (! isset($specByCode[$containerCode])) {
            throw new \InvalidArgumentException('subform dimension/metric requires matching subform_specs');
        }

        return $specByCode[$containerCode];
    }

    /**
     * @param  list<array{indexes: list<int>, rows: list<array{label: string, base: string, period_key: string, parts?: list<mixed>, values: list<float|int|null>}>}>  $grains
     * @param  list<array{fieldId: string, aggregation: string, name: string}>  $metrics
     * @return list<array{label: string, base: string, period_key: string, parts: list<mixed>, values: list<float|int|null>}>
     */
    private function mergeAggregateGrainRows(array $grains, array $metrics): array
    {
        $merged = [];
        $order = [];
        foreach ($grains as $grain) {
            foreach ($grain['rows'] as $row) {
                $key = $this->aggregateAlignKey($row);
                if (! isset($merged[$key])) {
                    $values = [];
                    foreach ($metrics as $metric) {
                        $values[] = $this->missingGrainValue($metric['aggregation']);
                    }
                    $merged[$key] = [
                        'label' => $row['label'],
                        'base' => $row['base'],
                        'period_key' => $row['period_key'],
                        'parts' => is_array($row['parts'] ?? null) ? $row['parts'] : [],
                        'values' => $values,
                    ];
                    $order[] = $key;
                }
                foreach ($grain['indexes'] as $local => $global) {
                    $merged[$key]['values'][$global] = array_key_exists($local, $row['values'])
                        ? $row['values'][$local]
                        : $this->missingGrainValue($metrics[$global]['aggregation']);
                }
            }
        }
        $rows = [];
        foreach ($order as $key) {
            $rows[] = $merged[$key];
        }

        return $rows;
    }

    /**
     * @param  array{label?: string, base?: string, period_key?: string, parts?: list<mixed>}  $row
     */
    private function aggregateAlignKey(array $row): string
    {
        return json_encode([
            'parts' => is_array($row['parts'] ?? null) ? $row['parts'] : [],
            'label' => (string) ($row['label'] ?? ''),
            'base' => (string) ($row['base'] ?? ''),
            'period_key' => (string) ($row['period_key'] ?? ''),
        ], JSON_UNESCAPED_UNICODE);
    }

    private function missingGrainValue(string $aggregation): float|int|null
    {
        if ($aggregation === 'avg' || $aggregation === 'min' || $aggregation === 'max') {
            return null;
        }

        return 0;
    }

    /**
     * @param  list<array{label: string, base: string, period_key: string, parts: list<mixed>, values: list<float|int|null>}>  $rows
     * @return list<array{label: string, base: string, period_key: string, parts: list<mixed>, values: list<float|int|null>}>
     */
    private function sortAndLimitAggregateRows(array $rows, string $sort, int $limit): array
    {
        $nameSort = $sort === 'name_asc' || $sort === 'name_desc';
        $ascending = $sort === 'metric_asc' || $sort === 'name_asc';
        usort($rows, function (array $left, array $right) use ($nameSort, $ascending, $sort): int {
            if ($nameSort) {
                $compared = strcmp((string) $left['label'], (string) $right['label']);

                return $ascending ? $compared : -$compared;
            }
            $leftValue = $left['values'][0] ?? 0;
            $rightValue = $right['values'][0] ?? 0;
            $leftNumber = is_numeric($leftValue) ? (float) $leftValue : 0.0;
            $rightNumber = is_numeric($rightValue) ? (float) $rightValue : 0.0;
            $compared = $leftNumber <=> $rightNumber;
            if ($compared === 0) {
                return strcmp((string) $left['label'], (string) $right['label']);
            }

            return $sort === 'metric_asc' ? $compared : -$compared;
        });
        if ($limit > 0 && count($rows) > $limit) {
            $rows = array_slice($rows, 0, $limit);
        } elseif ($limit <= 0 && count($rows) > self::MAX_AGGREGATE_CATEGORIES * 2) {
            throw new \RuntimeException('AGGREGATE_CATEGORY_LIMIT_EXCEEDED');
        }

        return $rows;
    }

    /**
     * @param  list<array{fieldId: string, aggregation: string, name: string}>  $metrics
     * @param  list<float|int|null>  $values
     * @return array<string, float|int|null>
     */
    private function totalsByMetricField(array $metrics, array $values): array
    {
        $totals = [];
        foreach ($metrics as $index => $metric) {
            $totals[$metric['fieldId']] = array_key_exists($index, $values)
                ? $values[$index]
                : $this->missingGrainValue($metric['aggregation']);
        }

        return $totals;
    }

    /**
     * 中间取数和最终展示分开限制。
     * 混合指标要先拿全部分组再合并排序，有 TopN 时不能提前套用 4000 分类上限。
     *
     * @return array{mongoLimit: int|null, rejectAbove: int|null}
     */
    private function aggregateGroupFetchBounds(int $limit, bool $compareActive, bool $deferUnorderedCap): array
    {
        if ($compareActive) {
            return [
                'mongoLimit' => self::MAX_AGGREGATE_CATEGORIES + 1,
                'rejectAbove' => self::MAX_AGGREGATE_CATEGORIES,
            ];
        }
        if ($limit > 0) {
            return ['mongoLimit' => $limit, 'rejectAbove' => null];
        }
        if ($deferUnorderedCap) {
            return ['mongoLimit' => null, 'rejectAbove' => null];
        }
        $cap = self::MAX_AGGREGATE_CATEGORIES * 2;

        return ['mongoLimit' => $cap + 1, 'rejectAbove' => $cap];
    }

    /**
     * @param  array<string, mixed>  $match
     * @param  array<string, mixed>  $lineMatchByContainer
     * @param  array{container_code: string, container_field_id: string}|null  $expandSpec
     * @param  array<string, string>  $fieldTypes
     * @param  list<array{fieldId: string, aggregation: string, name: string}>  $metrics
     * @return list<float|int|null>
     */
    private function fetchAggregateTotals(
        string $dbName,
        string $instancesColl,
        string $linesColl,
        array $match,
        array $lineMatchByContainer,
        ?array $expandSpec,
        array $fieldTypes,
        array $metrics
    ): array {
        $pipeline = [['$match' => $match]];
        if ($expandSpec !== null) {
            $pipeline = array_merge(
                $pipeline,
                $this->buildSubformExpandStages($expandSpec, $linesColl, $lineMatchByContainer, $fieldTypes)
            );
        }
        $totalAdd = [];
        foreach ($metrics as $index => $metric) {
            $path = $this->aggregateFieldPath($metric['fieldId'], $expandSpec);
            $totalAdd['__m'.$index] = $this->numericValueExpr($path);
            $totalAdd['__c'.$index] = [
                '$cond' => [
                    ['$in' => ['$'.$path, [null, '', []]]],
                    0,
                    1,
                ],
            ];
            $totalAdd['__d'.$index] = $this->displayValueExpr($path);
        }
        $pipeline[] = ['$addFields' => $totalAdd];
        $totalGroup = ['_id' => null];
        foreach ($metrics as $index => $metric) {
            $totalGroup['m'.$index] = $this->metricGroupExpr($metric['aggregation'], $index);
            if ($metric['aggregation'] === 'sum') {
                $totalGroup['n'.$index] = $this->sumValidCountExpr($index);
            }
        }
        $pipeline[] = ['$group' => $totalGroup];
        $docs = $this->mongoWriter->aggregate($dbName, $instancesColl, $pipeline);
        $totalRow = is_array($docs[0] ?? null) ? $docs[0] : [];
        $totals = [];
        foreach ($metrics as $index => $metric) {
            $totals[] = $this->resolveMetricTotal($totalRow, $metric['aggregation'], $index);
        }

        return $totals;
    }

    private function fetchAggregateGroups(
        string $dbName,
        string $instancesColl,
        string $linesColl,
        array $match,
        array $lineMatchByContainer,
        ?array $expandSpec,
        array $fieldTypes,
        array $dimensions,
        array $metrics,
        array $comparison,
        string $sort,
        int $limit,
        bool $oncePerInstance = false,
        bool $deferUnorderedCap = false
    ): array {
        $compareActive = DashboardAggregateComparison::isActive($comparison);
        $pipeline = [['$match' => $match]];
        if ($expandSpec !== null) {
            $pipeline = array_merge(
                $pipeline,
                $this->buildSubformExpandStages(
                    $expandSpec,
                    $linesColl,
                    $lineMatchByContainer,
                    $fieldTypes,
                    $oncePerInstance
                )
            );
        }

        $addFields = [];
        $dimExprs = [];
        $baseExprs = [];
        $pkExpr = '';
        $timeField = $compareActive ? $comparison['time_field'] : '';
        foreach ($dimensions as $dimension) {
            $path = $this->aggregateFieldPath($dimension['fieldId'], $expandSpec);
            $fieldType = $fieldTypes[$dimension['fieldId']] ?? 'text';
            $expr = $this->dimensionBucketExpr(
                $path,
                $fieldType,
                $dimension['dateGranularity'],
                $dimension['dateFormat']
            );
            $dimExprs[] = $expr;
            if ($timeField !== '' && $dimension['fieldId'] === $timeField) {
                $pkExpr = $this->periodKeyBucketExpr($path, $fieldType, $comparison['granularity']);
            } else {
                $baseExprs[] = $expr;
            }
        }
        $addFields['__dim'] = $this->concatDimExpr($dimExprs, '数据');
        $addFields['__base'] = $this->concatDimExpr($baseExprs, '');
        $addFields['__pk'] = $pkExpr !== '' && $pkExpr !== null ? $pkExpr : '';
        foreach ($metrics as $index => $metric) {
            $path = $this->aggregateFieldPath($metric['fieldId'], $expandSpec);
            $addFields['__m'.$index] = $this->numericValueExpr($path);
            $addFields['__c'.$index] = [
                '$cond' => [
                    ['$in' => ['$'.$path, [null, '', []]]],
                    0,
                    1,
                ],
            ];
            $addFields['__d'.$index] = $this->displayValueExpr($path);
        }
        $pipeline[] = ['$addFields' => $addFields];

        $groupId = $compareActive
            ? ['dim' => '$__dim', 'base' => '$__base', 'pk' => '$__pk']
            : '$__dim';
        if (count($dimExprs) > 1) {
            // 显示名称可相同，独立维度值仍须区分，避免连接符导致不同组合合并。
            if (! is_array($groupId)) {
                $groupId = ['dim' => $groupId];
            }
            $groupId['parts'] = $dimExprs;
        }
        if ($oncePerInstance) {
            $instanceId = is_array($groupId) ? $groupId : ['dim' => $groupId];
            $instanceId['iid'] = '$_id';
            $firstPass = ['_id' => $instanceId];
            foreach ($metrics as $index => $metric) {
                $firstPass['__m'.$index] = ['$first' => '$__m'.$index];
                $firstPass['__c'.$index] = ['$first' => '$__c'.$index];
                $firstPass['__d'.$index] = ['$first' => '$__d'.$index];
            }
            $pipeline[] = ['$group' => $firstPass];
            $groupId = ['dim' => '$_id.dim'];
            if ($compareActive) {
                $groupId['base'] = '$_id.base';
                $groupId['pk'] = '$_id.pk';
            }
            if (count($dimExprs) > 1) {
                $groupId['parts'] = '$_id.parts';
            } elseif (! $compareActive) {
                $groupId = '$_id.dim';
            }
        }
        $group = ['_id' => $groupId];
        foreach ($metrics as $index => $metric) {
            $group['m'.$index] = $this->metricGroupExpr($metric['aggregation'], $index);
            if ($metric['aggregation'] === 'sum') {
                $group['n'.$index] = $this->sumValidCountExpr($index);
            }
        }
        $pipeline[] = ['$group' => $group];

        $postFields = [];
        foreach ($metrics as $index => $metric) {
            if ($metric['aggregation'] === 'distinct_count') {
                $postFields['m'.$index] = [
                    '$size' => [
                        '$filter' => [
                            'input' => ['$ifNull' => ['$m'.$index, []]],
                            'as' => 'distinctValue',
                            'cond' => [
                                '$gt' => [
                                    ['$strLenCP' => ['$trim' => ['input' => ['$ifNull' => ['$$distinctValue', '']]]]],
                                    0,
                                ],
                            ],
                        ],
                    ],
                ];
            } else {
                $postFields['m'.$index] = ['$ifNull' => ['$m'.$index, 0]];
            }
        }
        if ($postFields !== []) {
            $pipeline[] = ['$addFields' => $postFields];
        }
        if ($sort !== '') {
            $pipeline[] = ['$sort' => $this->aggregateSortSpec($sort)];
        }
        $fetchBounds = $this->aggregateGroupFetchBounds($limit, $compareActive, $deferUnorderedCap);
        if ($fetchBounds['mongoLimit'] !== null) {
            $pipeline[] = ['$limit' => $fetchBounds['mongoLimit']];
        }

        $grouped = $this->mongoWriter->aggregate($dbName, $instancesColl, $pipeline);
        $rows = [];
        foreach ($grouped as $doc) {
            if (! is_array($doc)) {
                continue;
            }
            $id = $doc['_id'] ?? '';
            $parts = [];
            if (is_array($id)) {
                $label = trim((string) ($id['dim'] ?? ''));
                $base = trim((string) ($id['base'] ?? ''));
                $pk = trim((string) ($id['pk'] ?? ''));
                if (isset($id['parts']) && is_array($id['parts'])) {
                    $parts = array_values($id['parts']);
                }
            } else {
                $label = trim((string) $id);
                $base = '';
                $pk = '';
            }
            $values = [];
            foreach ($metrics as $index => $metric) {
                $values[] = $metric['aggregation'] === 'sum'
                    ? $this->readSumAggregate($doc, $index)
                    : $this->asAggregateNumber($doc['m'.$index] ?? 0, $metric['aggregation']);
            }
            $rows[] = [
                'label' => $label !== '' ? $label : '未分类',
                'base' => $base,
                'period_key' => $pk,
                'parts' => $parts,
                'values' => $values,
            ];
        }
        $rejectAbove = $fetchBounds['rejectAbove'];
        if ($rejectAbove !== null && count($rows) > $rejectAbove) {
            throw new \RuntimeException('AGGREGATE_CATEGORY_LIMIT_EXCEEDED');
        }

        return $rows;
    }

    /**
     * @param  list<array<string, mixed>|string>  $exprs
     */
    private function concatDimExpr(array $exprs, string $empty): array|string
    {
        if ($exprs === []) {
            return $empty;
        }
        if (count($exprs) === 1) {
            return $exprs[0];
        }
        $concat = [];
        foreach ($exprs as $i => $expr) {
            if ($i > 0) {
                $concat[] = ' / ';
            }
            $concat[] = [
                '$convert' => [
                    'input' => $expr,
                    'to' => 'string',
                    'onError' => '未分类',
                    'onNull' => '未分类',
                ],
            ];
        }

        return ['$concat' => $concat];
    }

    /**
     * @return array<string, mixed>|string
     */
    private function periodKeyBucketExpr(string $path, string $fieldType, string $granularity): array|string
    {
        if (! $this->isDashboardDateType($fieldType)) {
            return '';
        }
        $fieldTypeExpr = ['$type' => '$'.$path];
        $dateExpr = [
            '$switch' => [
                'branches' => [
                    [
                        'case' => ['$eq' => [$fieldTypeExpr, 'date']],
                        'then' => '$'.$path,
                    ],
                    [
                        'case' => ['$in' => [$fieldTypeExpr, ['int', 'long', 'double', 'decimal']]],
                        'then' => [
                            '$convert' => [
                                'input' => '$'.$path,
                                'to' => 'date',
                                'onError' => null,
                                'onNull' => null,
                            ],
                        ],
                    ],
                ],
                'default' => [
                    '$convert' => [
                        'input' => $this->displayValueExpr($path),
                        'to' => 'date',
                        'onError' => null,
                        'onNull' => null,
                    ],
                ],
            ],
        ];

        return [
            '$let' => [
                'vars' => ['dt' => $dateExpr],
                'in' => [
                    '$cond' => [
                        ['$eq' => ['$$dt', null]],
                        '',
                        $this->formatPeriodKeyExpr('$$dt', $granularity),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatPeriodKeyExpr(string $dateRef, string $granularity): array
    {
        $tz = 'Asia/Shanghai';
        $year = ['$dateToString' => ['format' => '%Y', 'date' => $dateRef, 'timezone' => $tz]];
        $month = ['$dateToString' => ['format' => '%m', 'date' => $dateRef, 'timezone' => $tz]];
        $day = ['$dateToString' => ['format' => '%d', 'date' => $dateRef, 'timezone' => $tz]];
        $quarter = [
            '$toString' => [
                '$add' => [
                    1,
                    ['$floor' => [
                        '$divide' => [
                            ['$subtract' => [['$month' => ['date' => $dateRef, 'timezone' => $tz]], 1]],
                            3,
                        ],
                    ]],
                ],
            ],
        ];
        $weekNum = [
            '$ceil' => [
                '$divide' => [
                    ['$dayOfYear' => ['date' => $dateRef, 'timezone' => $tz]],
                    7,
                ],
            ],
        ];
        $week = [
            '$cond' => [
                ['$lt' => [$weekNum, 10]],
                ['$concat' => ['0', ['$toString' => $weekNum]]],
                ['$toString' => $weekNum],
            ],
        ];

        return match ($granularity) {
            'year' => $year,
            'year_quarter' => ['$concat' => [$year, '-Q', $quarter]],
            'year_week' => ['$concat' => [$year, '-W', $week]],
            'year_month_day' => ['$concat' => [$year, '-', $month, '-', $day]],
            default => ['$concat' => [$year, '-', $month]],
        };
    }

    /**
     * @param  list<array{label: string, base: string, period_key: string, values: list<float|int>}>  $rows
     * @param  list<array{fieldId: string, aggregation: string, name: string}>  $metrics
     * @param  array<string, float|int>  $totals
     * @param  array{mode: string, time_field: string, granularity: string, display: string}  $comparison
     * @return array<string, mixed>
     */
    private function packAggregateResult(array $rows, array $metrics, array $totals, array $comparison): array
    {
        $categories = [];
        $seriesValues = [];
        foreach ($metrics as $index => $metric) {
            $seriesValues[$index] = [];
        }
        foreach ($rows as $row) {
            $categories[] = $row['label'] !== '' ? $row['label'] : '未分类';
            foreach ($metrics as $index => $metric) {
                $seriesValues[$index][] = is_array($row['values']) && array_key_exists($index, $row['values'])
                    ? $row['values'][$index]
                    : 0;
            }
        }
        $series = [];
        foreach ($metrics as $index => $metric) {
            $series[] = [
                'fieldId' => $metric['fieldId'],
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
            'comparison' => $comparison,
        ];
    }

    /**
     * @param  array{container_code: string, container_field_id: string}  $expandSpec
     * @param  array<string, mixed>  $lineMatchByContainer
     * @param  array<string, string>  $fieldTypes
     * @return list<array<string, mixed>>
     */
    private function buildSubformExpandStages(
        array $expandSpec,
        string $linesColl,
        array $lineMatchByContainer,
        array $fieldTypes,
        bool $keepEmpty = false
    ): array {
        $lookupMatch = [
            '$expr' => ['$eq' => ['$instance_id', '$$iid']],
            'subform_field_id' => $expandSpec['container_field_id'],
        ];
        $lookupPipeline = [['$match' => $lookupMatch]];
        $lineGroup = $lineMatchByContainer[$expandSpec['container_field_id']] ?? null;
        if (is_array($lineGroup)) {
            $parts = [];
            foreach ($lineGroup['filters'] as $filter) {
                $operator = $filter['operator'] ?? '';
                if ($operator === 'not_empty') {
                    $operator = 'is_not_empty';
                }
                $vk = $filter['value_key'] ?? '';
                if ($vk === '' || $operator === '') {
                    continue;
                }
                $dotted = is_string($filter['fieldId'] ?? null)
                    ? $filter['fieldId']
                    : ($expandSpec['container_code'].'.'.$vk);
                $condition = $this->buildSingleFilterCondition(
                    $vk,
                    $operator,
                    $filter['value'] ?? null,
                    $fieldTypes[$dotted] ?? ($fieldTypes[$vk] ?? 'text'),
                    'values.',
                    (string) ($filter['match'] ?? '')
                );
                if ($condition !== []) {
                    $parts[] = $condition;
                }
            }
            if ($parts !== []) {
                $lookupPipeline[] = ['$match' => count($parts) === 1 ? $parts[0] : ['$and' => $parts]];
            }
            $anyFilters = is_array($lineGroup['any_filters'] ?? null) ? $lineGroup['any_filters'] : [];
            $anyParts = [];
            foreach ($anyFilters as $filter) {
                if (! is_array($filter)) {
                    continue;
                }
                $operator = $filter['operator'] ?? '';
                if ($operator === 'not_empty') {
                    $operator = 'is_not_empty';
                }
                $vk = $filter['value_key'] ?? '';
                if ($vk === '' || $operator === '') {
                    continue;
                }
                $dotted = is_string($filter['fieldId'] ?? null)
                    ? $filter['fieldId']
                    : ($expandSpec['container_code'].'.'.$vk);
                $condition = $this->buildSingleFilterCondition(
                    $vk,
                    $operator,
                    $filter['value'] ?? null,
                    $fieldTypes[$dotted] ?? ($fieldTypes[$vk] ?? 'text'),
                    'values.',
                    (string) ($filter['match'] ?? '')
                );
                if ($condition !== []) {
                    $anyParts[] = $condition;
                }
            }
            if ($anyParts !== []) {
                $exemptIds = [];
                $exempt = is_array($lineGroup['any_exempt_ids'] ?? null) ? $lineGroup['any_exempt_ids'] : [];
                foreach ($exempt as $hex => $enabled) {
                    if ($enabled && is_string($hex) && strlen($hex) === 24 && ctype_xdigit($hex)) {
                        $exemptIds[] = new ObjectId($hex);
                    }
                }
                if ($exemptIds !== []) {
                    $anyParts[] = ['instance_id' => ['$in' => $exemptIds]];
                }
                $lookupPipeline[] = ['$match' => count($anyParts) === 1 ? $anyParts[0] : ['$or' => $anyParts]];
            }
        }

        return [
            ['$lookup' => [
                'from' => $linesColl,
                'let' => ['iid' => '$_id'],
                'pipeline' => $lookupPipeline,
                'as' => '__lines',
            ]],
            ['$unwind' => ['path' => '$__lines', 'preserveNullAndEmptyArrays' => $keepEmpty]],
        ];
    }

    /**
     * @param  array{container_code: string, container_field_id: string}|null  $expandSpec
     */
    private function aggregateFieldPath(string $fieldId, ?array $expandSpec): string
    {
        if (! str_contains($fieldId, '.')) {
            return 'root_values.'.$fieldId;
        }
        [$container, $valueKey] = array_pad(explode('.', $fieldId, 2), 2, '');
        if ($expandSpec !== null && $container === $expandSpec['container_code']) {
            return '__lines.values.'.$valueKey;
        }

        return 'root_values.'.$fieldId;
    }

    /**
     * @return array<string, mixed>
     */
    private function numericValueExpr(string $path): array
    {
        return [
            '$convert' => [
                'input' => '$'.$path,
                'to' => 'double',
                'onError' => null,
                'onNull' => null,
            ],
        ];
    }

    /**
     * 分组/去重用的展示文本：对象取 name/label，数组顿号拼接。
     * 不能用 $toString：成员/部门/select 存的是对象，$toString 会让整条聚合失败。
     *
     * @return array<string, mixed>
     */
    private function displayValueExpr(string $path): array
    {
        return $this->stringifyFieldExpr($path, '、');
    }

    /**
     * 筛选比较用的文本：分隔符与 FormInstanceQueryService 一致（逗号+空格）。
     *
     * @return array<string, mixed>
     */
    private function normalizedFieldExpr(string $path): array
    {
        return $this->stringifyFieldExpr($path, ', ');
    }

    /**
     * @return array<string, mixed>
     */
    private function stringifyFieldExpr(string $path, string $joiner): array
    {
        $raw = str_starts_with($path, '$') || str_starts_with($path, '$$') ? $path : '$'.$path;

        return [
            '$let' => [
                'vars' => ['raw' => $raw],
                'in' => [
                    '$cond' => [
                        ['$isArray' => '$$raw'],
                        [
                            '$reduce' => [
                                'input' => '$$raw',
                                'initialValue' => '',
                                'in' => [
                                    '$let' => [
                                        'vars' => ['part' => $this->scalarDisplayExpr('$$this')],
                                        'in' => [
                                            '$cond' => [
                                                ['$eq' => ['$$part', '']],
                                                '$$value',
                                                [
                                                    '$cond' => [
                                                        ['$eq' => ['$$value', '']],
                                                        '$$part',
                                                        ['$concat' => ['$$value', $joiner, '$$part']],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        $this->scalarDisplayExpr('$$raw'),
                    ],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function scalarDisplayExpr(string $ref): array
    {
        return [
            '$cond' => [
                ['$eq' => [['$type' => $ref], 'object']],
                $this->objectDisplayExpr($ref),
                $this->convertToStringExpr($ref),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function convertToStringExpr(string $expr): array
    {
        return $this->convertToStringExprFrom($expr);
    }

    /**
     * @return array<string, mixed>
     */
    private function objectDisplayExpr(string $ref): array
    {
        // 键名与前端 displayDashboardValue 对齐；$ifNull 必须是 [expr, replacement] 两个参数。
        $fallback = '';
        foreach (array_reverse([
            'name',
            'label',
            'title',
            'displayName',
            'departmentName',
            'deptName',
            'userName',
            'nickName',
            'path',
        ]) as $key) {
            $fallback = ['$ifNull' => [$ref.'.'.$key, $fallback]];
        }

        return $this->convertToStringExprFrom($fallback);
    }

    /**
     * @param  array<string, mixed>|string  $expr
     * @return array<string, mixed>
     */
    private function convertToStringExprFrom(array|string $expr): array
    {
        return [
            '$convert' => [
                'input' => $expr,
                'to' => 'string',
                'onError' => '',
                'onNull' => '',
            ],
        ];
    }

    /**
     * @return array<string, mixed>|string
     */
    private function dimensionBucketExpr(string $path, string $fieldType, string $granularity, string $format): array|string
    {
        $display = $this->displayValueExpr($path);
        if (! in_array($fieldType, ['date', 'datetime', 'dateRange', 'date_range', 'date_time'], true)) {
            return [
                '$let' => [
                    'vars' => ['label' => $display],
                    'in' => [
                        '$cond' => [
                            ['$eq' => ['$$label', '']],
                            '未分类',
                            '$$label',
                        ],
                    ],
                ],
            ];
        }

        $fieldTypeExpr = ['$type' => '$'.$path];
        $dateExpr = [
            '$switch' => [
                'branches' => [
                    [
                        'case' => ['$eq' => [$fieldTypeExpr, 'date']],
                        'then' => '$'.$path,
                    ],
                    [
                        'case' => ['$in' => [$fieldTypeExpr, ['int', 'long', 'double', 'decimal']]],
                        'then' => [
                            '$convert' => [
                                'input' => '$'.$path,
                                'to' => 'date',
                                'onError' => null,
                                'onNull' => null,
                            ],
                        ],
                    ],
                ],
                'default' => [
                    '$convert' => [
                        'input' => $display,
                        'to' => 'date',
                        'onError' => null,
                        'onNull' => null,
                    ],
                ],
            ],
        ];

        return [
            '$let' => [
                'vars' => ['dt' => $dateExpr],
                'in' => [
                    '$cond' => [
                        ['$eq' => ['$$dt', null]],
                        '未分类',
                        $this->formatDateBucketExpr('$$dt', $granularity, $format),
                    ],
                ],
            ],
        ];
    }

    /**
     * 日期维度标签与前端 dateFormatForGranularity 对齐。
     *
     * @return array<string, mixed>
     */
    private function formatDateBucketExpr(string $dateRef, string $granularity, string $format): array
    {
        $tz = 'Asia/Shanghai';
        $year = ['$dateToString' => ['format' => '%Y', 'date' => $dateRef, 'timezone' => $tz]];
        $month = ['$dateToString' => ['format' => '%m', 'date' => $dateRef, 'timezone' => $tz]];
        $day = ['$dateToString' => ['format' => '%d', 'date' => $dateRef, 'timezone' => $tz]];
        $quarter = [
            '$toString' => [
                '$add' => [
                    1,
                    ['$floor' => [
                        '$divide' => [
                            ['$subtract' => [['$month' => ['date' => $dateRef, 'timezone' => $tz]], 1]],
                            3,
                        ],
                    ]],
                ],
            ],
        ];
        $weekNum = [
            '$ceil' => [
                '$divide' => [
                    ['$dayOfYear' => ['date' => $dateRef, 'timezone' => $tz]],
                    7,
                ],
            ],
        ];
        $week = [
            '$cond' => [
                ['$lt' => [$weekNum, 10]],
                ['$concat' => ['0', ['$toString' => $weekNum]]],
                ['$toString' => $weekNum],
            ],
        ];

        return match ($granularity) {
            'year' => $format === 'YYYY'
                ? $year
                : ['$concat' => [$year, '年']],
            'year_quarter' => $format === 'YYYY/Qq'
                ? ['$concat' => [$year, '/Q', $quarter]]
                : ['$concat' => [$year, '年Q', $quarter]],
            'year_week' => $format === 'YYYY/WW周'
                ? ['$concat' => [$year, '/', $week, '周']]
                : ['$concat' => [$year, '年第', $week, '周']],
            'year_month_day' => match ($format) {
                'YYYY-MM-DD' => ['$concat' => [$year, '-', $month, '-', $day]],
                'YYYY/MM/DD' => ['$concat' => [$year, '/', $month, '/', $day]],
                default => ['$concat' => [$year, '年', $month, '月', $day, '日']],
            },
            default => match ($format) {
                'YYYY/MM月' => ['$concat' => [$year, '/', $month, '月']],
                'YYYY/MM' => ['$concat' => [$year, '/', $month]],
                'YY/MM' => ['$concat' => [
                    ['$substrBytes' => [$year, 2, 2]],
                    '/',
                    $month,
                ]],
                default => ['$concat' => [$year, '年', $month, '月']],
            },
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function metricGroupExpr(string $aggregation, int $index): array
    {
        return match ($aggregation) {
            'avg' => ['$avg' => '$__m'.$index],
            'min' => ['$min' => '$__m'.$index],
            'max' => ['$max' => '$__m'.$index],
            'count' => ['$sum' => '$__c'.$index],
            'distinct_count' => [
                '$addToSet' => [
                    '$cond' => [
                        [
                            '$gt' => [
                                ['$strLenCP' => ['$trim' => ['input' => ['$ifNull' => ['$__d'.$index, '']]]]],
                                0,
                            ],
                        ],
                        '$__d'.$index,
                        '$$REMOVE',
                    ],
                ],
            ],
            // $ifNull 只让空值不参与累加；全空与真实 0 仍靠 sumValidCountExpr 区分。
            default => ['$sum' => ['$ifNull' => ['$__m'.$index, 0]]],
        };
    }

    /**
     * SUM 的有效数值条数。$sum 在全空和真实 0 时都得到 0，必须另计成功转换的条数。
     *
     * @return array<string, mixed>
     */
    private function sumValidCountExpr(int $index): array
    {
        return [
            '$sum' => [
                '$cond' => [
                    ['$eq' => ['$__m'.$index, null]],
                    0,
                    1,
                ],
            ],
        ];
    }

    /**
     * 无分组文档表示筛选后没有记录，沿用原来的 0。
     * 有记录但 SUM 没有有效数值时返回 null，真实 0 与正负抵消仍返回 0。
     */
    private function resolveMetricTotal(array $totalRow, string $aggregation, int $index): float|int|null
    {
        if ($totalRow === []) {
            return $this->asAggregateNumber(0, $aggregation);
        }
        if ($aggregation === 'sum') {
            return $this->readSumAggregate($totalRow, $index);
        }
        $rawTotal = $totalRow['m'.$index] ?? 0;
        if ($aggregation === 'distinct_count' && is_array($rawTotal)) {
            $rawTotal = count(array_filter(
                $rawTotal,
                static fn ($value) => is_scalar($value) && trim((string) $value) !== ''
            ));
        }

        return $this->asAggregateNumber($rawTotal, $aggregation);
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function readSumAggregate(array $row, int $index): float|int|null
    {
        $countKey = 'n'.$index;
        if (! array_key_exists($countKey, $row)) {
            return $this->asAggregateNumber($row['m'.$index] ?? 0, 'sum');
        }
        $count = $row[$countKey];
        if (! is_numeric($count) || (float) $count <= 0) {
            return null;
        }

        return $this->asAggregateNumber($row['m'.$index] ?? 0, 'sum');
    }

    /**
     * @return array<string, int>
     */
    private function aggregateSortSpec(string $sort): array
    {
        return match ($sort) {
            'metric_asc' => ['m0' => 1, '_id' => 1],
            'name_asc' => ['_id' => 1],
            'name_desc' => ['_id' => -1],
            default => ['m0' => -1, '_id' => 1],
        };
    }

    private function asAggregateNumber(mixed $value, string $aggregation): float|int
    {
        if ($aggregation === 'distinct_count' && is_array($value)) {
            return count($value);
        }
        if ($aggregation === 'count' || $aggregation === 'distinct_count') {
            if (is_int($value)) {
                return $value;
            }
            if (is_numeric($value)) {
                return (int) round((float) $value);
            }

            return 0;
        }

        return $this->normalizeDashboardDecimal($value);
    }

    /**
     * 把 BSON double / Decimal128 收成十进制刻度内的 int 或 float，避免 JSON 带出二进制尾数。
     * 计数类结果不要走这里。
     */
    private function normalizeDashboardDecimal(mixed $value): float|int
    {
        if ($value instanceof \MongoDB\BSON\Decimal128) {
            $value = (string) $value;
        }
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $value = str_replace(',', '', trim($value));
        }
        if (! is_numeric($value)) {
            return 0;
        }
        $number = round((float) $value, self::AGGREGATE_DECIMAL_SCALE);
        if (! is_finite($number)) {
            return 0;
        }
        $whole = round($number);
        if (abs($number - $whole) < 1e-9 && $whole <= PHP_INT_MAX && $whole >= PHP_INT_MIN) {
            return (int) $whole;
        }

        return $number;
    }

    /**
     * 相对日期窗口，对齐前端 filter.ts 的本地日历语义（时区 Asia/Shanghai）。
     *
     * @return array<string, mixed>
     */
    private function buildDateWindowCondition(string $path, string $operator, string $fieldType): array
    {
        $tzName = config('app.timezone') ?: 'Asia/Shanghai';
        $tz = new \DateTimeZone(is_string($tzName) ? $tzName : 'Asia/Shanghai');
        $now = new \DateTimeImmutable('now', $tz);
        $startOfToday = $now->setTime(0, 0, 0);
        $window = match ($operator) {
            'today' => [$startOfToday, $startOfToday->modify('+1 day')],
            'yesterday' => [$startOfToday->modify('-1 day'), $startOfToday],
            'this_week' => (static function () use ($startOfToday) {
                $dow = (int) $startOfToday->format('N');
                $monday = $startOfToday->modify('-'.($dow - 1).' days');

                return [$monday, $monday->modify('+7 days')];
            })(),
            'this_month' => [
                $startOfToday->modify('first day of this month')->setTime(0, 0, 0),
                $startOfToday->modify('first day of next month')->setTime(0, 0, 0),
            ],
            'this_quarter' => (static function () use ($startOfToday) {
                $month = (int) $startOfToday->format('n');
                $qStart = (int) (floor(($month - 1) / 3) * 3) + 1;
                $start = $startOfToday->setDate((int) $startOfToday->format('Y'), $qStart, 1)->setTime(0, 0, 0);

                return [$start, $start->modify('+3 months')];
            })(),
            'this_year' => [
                $startOfToday->setDate((int) $startOfToday->format('Y'), 1, 1)->setTime(0, 0, 0),
                $startOfToday->setDate((int) $startOfToday->format('Y') + 1, 1, 1)->setTime(0, 0, 0),
            ],
            default => null,
        };
        if ($window === null) {
            return [];
        }
        [$start, $end] = $window;

        return [
            '$expr' => [
                '$and' => [
                    ['$gte' => [
                        $this->comparableFieldExpr($path, $fieldType),
                        ['$toDate' => $start->format('c')],
                    ]],
                    ['$lt' => [
                        $this->comparableFieldExpr($path, $fieldType),
                        ['$toDate' => $end->format('c')],
                    ]],
                ],
            ],
        ];
    }

    /**
     * @param  list<array{fieldId: string, operator: string, value?: mixed}>  $filters
     * @return array{0: list<array{fieldId: string, operator: string, value?: mixed}>, 1: list<array{fieldId: string, operator: string, value?: mixed}>}
     */
    private function partitionFilters(array $filters): array
    {
        $root = [];
        $subform = [];
        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            $fieldId = isset($filter['fieldId']) && is_string($filter['fieldId'])
                ? trim($filter['fieldId'])
                : '';
            if ($fieldId === '') {
                continue;
            }
            if (str_contains($fieldId, '.')) {
                $subform[] = $filter;
            } else {
                $root[] = $filter;
            }
        }

        return [$root, $subform];
    }

    /**
     * @param  list<array{fieldId: string, operator: string, value?: mixed}>  $subformFilters
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @return list<array{
     *   spec: array{container_code: string, container_field_id: string, value_keys: list<string>},
     *   filters: list<array{fieldId: string, operator: string, value?: mixed, value_key: string}>
     * }>
     */
    private function groupSubformFilters(array $subformFilters, array $subformSpecs): array
    {
        $specsByCode = [];
        foreach ($subformSpecs as $spec) {
            $specsByCode[$spec['container_code']] = $spec;
        }

        $grouped = [];
        foreach ($subformFilters as $filter) {
            $fieldId = trim((string) ($filter['fieldId'] ?? ''));
            if ($fieldId === '' || ! str_contains($fieldId, '.')) {
                continue;
            }
            [$containerCode, $valueKey] = array_pad(explode('.', $fieldId, 2), 2, '');
            $spec = $specsByCode[$containerCode] ?? null;
            if ($spec === null || $valueKey === '') {
                continue;
            }
            if (! in_array($valueKey, $spec['value_keys'], true)) {
                // 允许筛选未在显示列中的子字段：扩展 value_keys 语义，仍要求容器在 specs 中
                // 若 specs 来自绑定列可能不含该 key，仍用容器定位 lines
            }
            $grouped[$containerCode]['spec'] = $spec;
            $grouped[$containerCode]['filters'][] = [
                'fieldId' => $fieldId,
                'operator' => isset($filter['operator']) && is_string($filter['operator'])
                    ? trim($filter['operator'])
                    : '',
                'value' => $filter['value'] ?? null,
                'value_key' => $valueKey,
                'match' => ($filter['match'] ?? '') === 'number' ? 'number' : '',
            ];
        }

        return array_values(array_filter(
            $grouped,
            static fn ($group) => is_array($group['filters'] ?? null) && $group['filters'] !== []
        ));
    }

    /**
     * @param  list<list<string>>  $sets
     * @return list<string>
     */
    private function intersectHexIdSets(array $sets): array
    {
        if ($sets === []) {
            return [];
        }
        $first = array_shift($sets);
        if (! is_array($first)) {
            return [];
        }
        $result = array_fill_keys($first, true);
        foreach ($sets as $set) {
            if (! is_array($set)) {
                return [];
            }
            $allowed = array_fill_keys($set, true);
            foreach (array_keys($result) as $id) {
                if (! isset($allowed[$id])) {
                    unset($result[$id]);
                }
            }
        }

        return array_keys($result);
    }

    /**
     * @param  array{container_code: string, container_field_id: string, value_keys: list<string>}  $spec
     * @param  list<array{fieldId: string, operator: string, value?: mixed, value_key: string}>  $filters
     * @param  array<string, string>  $fieldTypes
     * @return list<string>
     */
    private function findInstanceIdsMatchingSubformFilters(
        string $dbName,
        int $systemId,
        array $spec,
        array $filters,
        array $fieldTypes,
        string $matchMode = 'all',
        array $requiredFilters = []
    ): array {
        $parts = [];
        foreach ($filters as $filter) {
            $operator = $filter['operator'] ?? '';
            if ($operator === 'not_empty') {
                $operator = 'is_not_empty';
            }
            $valueKey = $filter['value_key'] ?? '';
            if ($valueKey === '' || $operator === '') {
                continue;
            }
            $dotted = is_string($filter['fieldId'] ?? null)
                ? $filter['fieldId']
                : ($spec['container_code'].'.'.$valueKey);
            $condition = $this->buildSingleFilterCondition(
                $valueKey,
                $operator,
                $filter['value'] ?? null,
                $fieldTypes[$dotted] ?? ($fieldTypes[$valueKey] ?? 'text'),
                'values.',
                (string) ($filter['match'] ?? '')
            );
            if ($condition !== []) {
                $parts[] = $condition;
            }
        }
        if ($parts === []) {
            return [];
        }

        $requiredParts = [];
        foreach ($requiredFilters as $filter) {
            $requiredParts[] = $this->buildSingleFilterCondition(
                $filter['value_key'], $filter['operator'], $filter['value'] ?? null,
                $fieldTypes[$filter['fieldId']] ?? 'text', 'values.',
                (string) ($filter['match'] ?? '')
            );
        }
        $match = [
            '$and' => array_merge([
                ['subform_field_id' => $spec['container_field_id']],
            ], $requiredParts, $matchMode === 'any' ? [['$or' => $parts]] : $parts),
        ];

        $pipeline = [
            ['$match' => $match],
            ['$group' => ['_id' => '$instance_id']],
        ];
        $linesColl = $this->appObjectNames->mongoFormInstanceLines($systemId);
        $docs = $this->mongoWriter->aggregate($dbName, $linesColl, $pipeline);
        $ids = [];
        foreach ($docs as $doc) {
            if (! is_array($doc)) {
                continue;
            }
            $hex = $this->normalizeObjectIdHex($doc['_id'] ?? null);
            if ($hex !== '') {
                $ids[] = $hex;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  list<array{fieldId: string, operator: string, value?: mixed, value_key: string}>  $filters
     * @param  array<string, string>  $fieldTypes
     */
    private function subformLineMatchesFilters(array $values, array $filters, array $fieldTypes, array $anyFilters = [], bool $exempt = false): bool
    {
        foreach ($filters as $filter) {
            $operator = $filter['operator'] ?? '';
            if ($operator === 'not_empty') {
                $operator = 'is_not_empty';
            }
            $valueKey = $filter['value_key'] ?? '';
            if ($valueKey === '' || $operator === '') {
                return false;
            }
            $dotted = is_string($filter['fieldId'] ?? null) ? $filter['fieldId'] : $valueKey;
            $fieldType = $fieldTypes[$dotted] ?? ($fieldTypes[$valueKey] ?? 'text');
            $raw = $values[$valueKey] ?? null;
            if (! $this->scalarMatchesFilter($raw, $operator, $filter['value'] ?? null, $fieldType, ($filter['match'] ?? '') === 'number')) {
                return false;
            }
        }

        if ($anyFilters === [] || $exempt) {
            return true;
        }
        foreach ($anyFilters as $filter) {
            if ($this->scalarMatchesFilter($values[$filter['value_key']] ?? null, $filter['operator'], $filter['value'] ?? null, $fieldTypes[$filter['fieldId']] ?? 'text', ($filter['match'] ?? '') === 'number')) {
                return true;
            }
        }

        return false;
    }

    private function isNumericMatchOperator(string $operator): bool
    {
        return in_array($operator, ['eq', 'neq', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'between'], true);
    }

    /**
     * 区间数字比较：先确认能转成有限数值，再比较。非数字和空值不能命中「不等于 0」。
     *
     * @param  list<string>  $values
     */
    private function matchesFiniteNumeric(mixed $raw, string $operator, array $values): bool
    {
        $current = $this->parseFilterNumber($raw);
        if ($current === null) {
            return false;
        }
        $startRaw = $values[0] ?? '';
        $endRaw = $values[1] ?? '';
        $start = $startRaw === '' ? null : $this->parseFilterNumber($startRaw);
        $end = $endRaw === '' ? null : $this->parseFilterNumber($endRaw);
        $targets = [];
        foreach ($values as $value) {
            $number = $this->parseFilterNumber($value);
            if ($number !== null) {
                $targets[] = $number;
            }
        }

        return match ($operator) {
            'eq' => $start !== null && $current == $start,
            'neq' => $start !== null && $current != $start,
            'in' => $targets !== [] && in_array($current, $targets, false),
            'not_in' => $targets !== [] && ! in_array($current, $targets, false),
            'gt' => $start !== null && $current > $start,
            'gte' => $start !== null && $current >= $start,
            'lt' => $start !== null && $current < $start,
            'lte' => $start !== null && $current <= $start,
            'between' => ($start !== null || $end !== null)
                && ($startRaw === '' || $start !== null)
                && ($endRaw === '' || $end !== null)
                && ($start === null || $current >= $start)
                && ($end === null || $current <= $end),
            default => false,
        };
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    private function buildNumericMatchCondition(string $path, string $operator, array $values): array
    {
        $none = ['$expr' => ['$eq' => [1, 0]]];
        if ($operator === 'between') {
            $startRaw = $values[0] ?? '';
            $endRaw = $values[1] ?? '';
            if ($startRaw === '' && $endRaw === '') {
                return [];
            }
            $start = $startRaw === '' ? null : $this->parseFilterNumber($startRaw);
            $end = $endRaw === '' ? null : $this->parseFilterNumber($endRaw);
            if (($startRaw !== '' && $start === null) || ($endRaw !== '' && $end === null)) {
                return $none;
            }
            $parts = [];
            if ($start !== null) {
                $parts[] = ['$gte' => ['$$filterNumber', $start]];
            }
            if ($end !== null) {
                $parts[] = ['$lte' => ['$$filterNumber', $end]];
            }

            return $this->filterNumberExpr($path, $parts);
        }

        $targets = [];
        foreach ($values as $value) {
            $number = $this->parseFilterNumber($value);
            if ($number !== null) {
                $targets[] = $number;
            }
        }
        if ($targets === []) {
            return $none;
        }
        if ($operator === 'in' || $operator === 'not_in') {
            $membership = ['$in' => ['$$filterNumber', $targets]];

            return $this->filterNumberExpr($path, [
                $operator === 'in' ? $membership : ['$not' => [$membership]],
            ]);
        }
        $comparison = match ($operator) {
            'eq' => '$eq',
            'neq' => '$ne',
            'gt' => '$gt',
            'gte' => '$gte',
            'lt' => '$lt',
            default => '$lte',
        };

        return $this->filterNumberExpr($path, [
            [$comparison => ['$$filterNumber', $targets[0]]],
        ]);
    }

    /**
     * 转换失败、NaN、正负无穷都不是有限数值。x - x = 0 只对有限数值成立，1e308 仍保留。
     *
     * @param  list<array<string, mixed>>  $comparisons
     * @return array<string, mixed>
     */
    private function filterNumberExpr(string $path, array $comparisons): array
    {
        return [
            '$expr' => [
                '$let' => [
                    'vars' => [
                        'filterNumber' => [
                            '$convert' => [
                                'input' => [
                                    '$trim' => [
                                        'input' => [
                                            '$convert' => [
                                                'input' => '$'.$path,
                                                'to' => 'string',
                                                'onError' => '',
                                                'onNull' => '',
                                            ],
                                        ],
                                        'chars' => " \t\r\n",
                                    ],
                                ],
                                'to' => 'double',
                                'onError' => null,
                                'onNull' => null,
                            ],
                        ],
                    ],
                    'in' => [
                        '$and' => array_merge([
                            ['$ne' => ['$$filterNumber', null]],
                            ['$isNumber' => '$$filterNumber'],
                            ['$eq' => [['$subtract' => ['$$filterNumber', '$$filterNumber']], 0]],
                        ], $comparisons),
                    ],
                ],
            ],
        ];
    }

    private function scalarMatchesFilter(mixed $raw, string $operator, mixed $value, string $fieldType, bool $numericMatch = false): bool
    {
        $values = $this->normalizeFilterValues($value);
        $text = is_scalar($raw) || $raw === null ? trim((string) ($raw ?? '')) : '';
        $numeric = is_numeric($raw) ? (float) $raw : (is_numeric($text) ? (float) $text : null);

        if ($this->isDashboardDateType($fieldType)) {
            return $this->scalarMatchesDateFilter($raw, $operator, $values);
        }
        if ($numericMatch && $this->isNumericMatchOperator($operator)) {
            return $this->matchesFiniteNumeric($raw, $operator, $values);
        }

        return match ($operator) {
            'is_empty' => $raw === null || $raw === '' || $raw === [],
            'is_not_empty' => ! ($raw === null || $raw === '' || $raw === []),
            'eq', 'in' => $values !== [] && (
                in_array($text, $values, true)
                || ($numeric !== null && in_array((string) $numeric, $values, true))
                || (is_numeric($values[0] ?? null) && $numeric !== null && $numeric == (float) $values[0])
            ),
            'neq', 'not_in' => $values === [] || ! (
                in_array($text, $values, true)
                || ($numeric !== null && in_array((string) $numeric, $values, true))
            ),
            'contains' => $values !== [] && $text !== '' && str_contains(mb_strtolower($text), mb_strtolower($values[0])),
            'not_contains' => $values === [] || $text === '' || ! str_contains(mb_strtolower($text), mb_strtolower($values[0])),
            'gt', 'gte', 'lt', 'lte' => $this->compareScalars($numeric ?? $text, $values[0] ?? '', $operator, $fieldType),
            'between' => $this->betweenScalars($numeric ?? $text, $values, $fieldType),
            default => false,
        };
    }

    private function compareScalars(float|string $left, string $right, string $operator, string $fieldType): bool
    {
        if ($right === '') {
            return false;
        }
        if (in_array($fieldType, ['number', 'currency', 'percent'], true) || (is_float($left) || is_numeric($left))) {
            $l = (float) $left;
            $r = (float) $right;

            return match ($operator) {
                'gt' => $l > $r,
                'gte' => $l >= $r,
                'lt' => $l < $r,
                'lte' => $l <= $r,
                default => false,
            };
        }
        $cmp = strcmp((string) $left, $right);

        return match ($operator) {
            'gt' => $cmp > 0,
            'gte' => $cmp >= 0,
            'lt' => $cmp < 0,
            'lte' => $cmp <= 0,
            default => false,
        };
    }

    /**
     * @param  list<string>  $values
     */
    private function betweenScalars(float|string $left, array $values, string $fieldType): bool
    {
        $start = $values[0] ?? '';
        $end = $values[1] ?? '';
        if ($start === '' && $end === '') {
            return false;
        }
        if ($start !== '' && ! $this->compareScalars($left, $start, 'gte', $fieldType)) {
            return false;
        }
        if ($end !== '' && ! $this->compareScalars($left, $end, 'lte', $fieldType)) {
            return false;
        }

        return true;
    }

    private function assertTenantReady(): void
    {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }
        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }
    }

    private function resolveDefinition(string $conn, int $systemId, int $definitionId): object
    {
        $defTable = $this->appObjectNames->formDefinitions($systemId);
        $def = DB::connection($conn)->table($defTable)->where('id', $definitionId)->first();
        if ($def === null) {
            throw new \InvalidArgumentException('definition_id not found');
        }

        return $def;
    }

    /**
     * 与数据管理列表一致：按栏目作用域取实例，不钉死 definition_id。
     * 表单每次保存会生成新 definition，历史实例仍挂旧 definition_id。
     *
     * @return array<string, mixed>
     */
    private function buildBaseMatch(int $systemId, int $columnId): array
    {
        // jdy2-g6：看板只算已提交的数据，草稿（没交上来的单子）默认不进合计 / 条数 / 排行；
        // 真要把草稿也算进去，设 forms.dashboard_include_drafts = true（默认 false）。
        $excluded = config('forms.dashboard_include_drafts', false)
            ? [self::STATUS_DELETED]
            : [self::STATUS_DELETED, self::STATUS_DRAFT];

        return [
            'system_id' => $systemId,
            'column_id' => $columnId,
            ...($this->creators !== null ? ['created_by' => ['$in' => $this->creators]] : []), // jdy2-xj
            'status' => ['$nin' => $excluded],
        ];
    }

    /**
     * @param  list<array{fieldId: string, operator: string, value?: mixed}>  $filters
     * @param  array<string, string>  $fieldTypes
     * @return array<string, mixed>
     */
    private function buildFilterExpression(array $filters, array $fieldTypes): array
    {
        $parts = [];
        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            $fieldId = isset($filter['fieldId']) && is_string($filter['fieldId'])
                ? trim($filter['fieldId'])
                : '';
            $operator = isset($filter['operator']) && is_string($filter['operator'])
                ? trim($filter['operator'])
                : '';
            if ($fieldId === '' || $operator === '' || str_contains($fieldId, '.')) {
                continue;
            }
            if ($operator === 'not_empty') {
                $operator = 'is_not_empty';
            }
            $condition = $this->buildSingleFilterCondition(
                $fieldId,
                $operator,
                $filter['value'] ?? null,
                $fieldTypes[$fieldId] ?? 'text',
                'root_values.',
                (string) ($filter['match'] ?? '')
            );
            if ($condition !== []) {
                $parts[] = $condition;
            }
        }

        if ($parts === []) {
            return [];
        }

        return count($parts) === 1 ? $parts[0] : ['$and' => $parts];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSingleFilterCondition(
        string $fieldId,
        string $operator,
        mixed $value,
        string $fieldType,
        string $pathPrefix = 'root_values.',
        string $match = ''
    ): array {
        if (str_contains($fieldId, '.')) {
            return [];
        }
        $path = $pathPrefix.$fieldId;
        $values = $this->normalizeFilterValues($value);
        if ($match === 'number' && ! $this->isDashboardDateType($fieldType) && $this->isNumericMatchOperator($operator)) {
            return $this->buildNumericMatchCondition($path, $operator, $values);
        }

        return match ($operator) {
            'is_empty' => [
                '$or' => [
                    [$path => ['$exists' => false]],
                    [$path => null],
                    [$path => ''],
                    [$path => []],
                ],
            ],
            'is_not_empty' => [
                '$and' => [
                    [$path => ['$exists' => true]],
                    [$path => ['$nin' => [null, '', []]]],
                ],
            ],
            'eq', 'in' => $this->isDashboardDateType($fieldType)
                ? $this->buildDateDaysCondition($path, $fieldType, $values, false)
                : $this->buildInCondition($path, $values),
            'neq', 'not_in' => $this->isDashboardDateType($fieldType)
                ? $this->buildDateDaysCondition($path, $fieldType, $values, true)
                : ['$nor' => [$this->buildInCondition($path, $values)]],
            'contains' => $values === [] ? [] : [
                '$expr' => [
                    '$regexMatch' => [
                        'input' => $this->normalizedFieldExpr($path),
                        'regex' => preg_quote($values[0], '/'),
                        'options' => 'i',
                    ],
                ],
            ],
            'not_contains' => $values === [] ? [] : [
                '$expr' => [
                    '$not' => [
                        '$regexMatch' => [
                            'input' => $this->normalizedFieldExpr($path),
                            'regex' => preg_quote($values[0], '/'),
                            'options' => 'i',
                        ],
                    ],
                ],
            ],
            'gt', 'gte', 'lt', 'lte' => $this->isDashboardDateType($fieldType)
                ? $this->buildDateCompareCondition($path, $fieldType, $values[0] ?? '', $operator)
                : $this->buildCompareCondition($path, $values[0] ?? '', $operator, $fieldType),
            'between' => $this->isDashboardDateType($fieldType)
                ? $this->buildDateBetweenCondition($path, $fieldType, $values)
                : $this->buildBetweenCondition($path, $values, $fieldType),
            'today', 'yesterday', 'this_week', 'this_month', 'this_quarter', 'this_year'
                => $this->buildDateWindowCondition($path, $operator, $fieldType),
            default => [],
        };
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    private function buildInCondition(string $path, array $values): array
    {
        if ($values === []) {
            return [$path => ['$exists' => true]];
        }

        return [
            '$or' => [
                [$path => ['$in' => $values]],
                [$path => ['$elemMatch' => ['$in' => $values]]],
                [
                    '$expr' => [
                        '$in' => [$this->normalizedFieldExpr($path), $values],
                    ],
                ],
            ],
        ];
    }

    /**
     * 日期等于/不等于按自然日。exclude 为真时排除这些天的全部时间，空值仍保留。
     *
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    private function buildDateDaysCondition(string $path, string $fieldType, array $values, bool $exclude): array
    {
        $ranges = [];
        foreach ($values as $value) {
            $day = $this->shanghaiDay($value);
            if ($day === null) {
                continue;
            }
            $ranges[] = $this->buildDateRangeCondition($path, $fieldType, $day, $day->modify('+1 day'));
        }
        if ($ranges === []) {
            return [];
        }
        if ($exclude) {
            return ['$nor' => $ranges];
        }

        return count($ranges) === 1 ? $ranges[0] : ['$or' => $ranges];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDateCompareCondition(
        string $path,
        string $fieldType,
        string $target,
        string $operator
    ): array {
        $day = $this->shanghaiDay($target);
        if ($day === null) {
            return [];
        }
        $next = $day->modify('+1 day');
        [$op, $bound] = match ($operator) {
            'gt' => ['$gte', $next],
            'gte' => ['$gte', $day],
            'lt' => ['$lt', $day],
            default => ['$lt', $next],
        };

        return [
            '$expr' => [
                $op => [
                    $this->comparableFieldExpr($path, $fieldType),
                    $this->mongoDateLiteral($bound),
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    private function buildDateBetweenCondition(string $path, string $fieldType, array $values): array
    {
        $parts = [];
        $start = $this->shanghaiDay($values[0] ?? '');
        $end = $this->shanghaiDay($values[1] ?? '');
        if ($start !== null) {
            $parts[] = [
                '$gte' => [
                    $this->comparableFieldExpr($path, $fieldType),
                    $this->mongoDateLiteral($start),
                ],
            ];
        }
        if ($end !== null) {
            $parts[] = [
                '$lt' => [
                    $this->comparableFieldExpr($path, $fieldType),
                    $this->mongoDateLiteral($end->modify('+1 day')),
                ],
            ];
        }
        if ($parts === []) {
            return [];
        }

        return ['$expr' => ['$and' => $parts]];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDateRangeCondition(
        string $path,
        string $fieldType,
        \DateTimeImmutable $start,
        \DateTimeImmutable $endExclusive
    ): array {
        return [
            '$expr' => [
                '$and' => [
                    ['$gte' => [
                        $this->comparableFieldExpr($path, $fieldType),
                        $this->mongoDateLiteral($start),
                    ]],
                    ['$lt' => [
                        $this->comparableFieldExpr($path, $fieldType),
                        $this->mongoDateLiteral($endExclusive),
                    ]],
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mongoDateLiteral(\DateTimeImmutable $date): array
    {
        return ['$toDate' => $date->format('c')];
    }

    private function shanghaiDay(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $tz = new \DateTimeZone('Asia/Shanghai');
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $matched) === 1) {
            return (new \DateTimeImmutable($matched[1].'-'.$matched[2].'-'.$matched[3], $tz))->setTime(0, 0, 0);
        }
        try {
            return (new \DateTimeImmutable($value, $tz))->setTime(0, 0, 0);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param  list<string>  $values
     */
    private function scalarMatchesDateFilter(mixed $raw, string $operator, array $values): bool
    {
        if (in_array($operator, ['is_empty', 'is_not_empty'], true)) {
            $empty = $raw === null || $raw === '' || $raw === [];

            return $operator === 'is_empty' ? $empty : ! $empty;
        }
        $text = is_scalar($raw) || $raw === null ? trim((string) ($raw ?? '')) : '';
        if ($operator === 'contains') {
            return $values !== [] && $text !== '' && str_contains(mb_strtolower($text), mb_strtolower($values[0]));
        }
        if ($operator === 'not_contains') {
            return $values === [] || $text === '' || ! str_contains(mb_strtolower($text), mb_strtolower($values[0]));
        }

        $instant = $this->valueInstant($raw);
        $days = [];
        foreach ($values as $value) {
            $day = $this->shanghaiDay($value);
            if ($day !== null) {
                $days[] = $day;
            }
        }
        if (in_array($operator, ['eq', 'in'], true)) {
            return $instant !== null && $this->instantHitsAnyDay($instant, $days);
        }
        if (in_array($operator, ['neq', 'not_in'], true)) {
            return $days === [] || $instant === null || ! $this->instantHitsAnyDay($instant, $days);
        }
        if ($operator === 'between') {
            return $instant !== null && $this->instantInDateBetween($instant, $values);
        }
        $bound = $days[0] ?? null;
        if ($bound === null || $instant === null) {
            return false;
        }
        $next = $bound->modify('+1 day');

        return match ($operator) {
            'gt' => $instant >= $next,
            'gte' => $instant >= $bound,
            'lt' => $instant < $bound,
            'lte' => $instant < $next,
            default => false,
        };
    }

    /**
     * @param  list<\DateTimeImmutable>  $days
     */
    private function instantHitsAnyDay(\DateTimeImmutable $instant, array $days): bool
    {
        foreach ($days as $day) {
            if ($instant >= $day && $instant < $day->modify('+1 day')) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string>  $values
     */
    private function instantInDateBetween(\DateTimeImmutable $instant, array $values): bool
    {
        $start = $this->shanghaiDay($values[0] ?? '');
        $end = $this->shanghaiDay($values[1] ?? '');
        if ($start !== null && $instant < $start) {
            return false;
        }
        if ($end !== null && $instant >= $end->modify('+1 day')) {
            return false;
        }

        return $start !== null || $end !== null;
    }

    private function valueInstant(mixed $raw): ?\DateTimeImmutable
    {
        $tz = new \DateTimeZone('Asia/Shanghai');
        if ($raw instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($raw)->setTimezone($tz);
        }
        if (is_int($raw) || (is_string($raw) && preg_match('/^\d{10,13}$/', trim($raw)) === 1)) {
            $number = (int) $raw;
            if ($number > 100000000000) {
                $number = intdiv($number, 1000);
            }

            return (new \DateTimeImmutable('@'.$number))->setTimezone($tz);
        }
        if (is_string($raw) && trim($raw) !== '') {
            try {
                return new \DateTimeImmutable(trim($raw), $tz);
            } catch (\Exception) {
                return null;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCompareCondition(
        string $path,
        string $target,
        string $operator,
        string $fieldType
    ): array {
        if ($target === '') {
            return [];
        }

        $mongoOp = match ($operator) {
            'gt' => '$gt',
            'gte' => '$gte',
            'lt' => '$lt',
            'lte' => '$lte',
            default => null,
        };
        if ($mongoOp === null) {
            return [];
        }

        if (in_array($fieldType, ['number', 'currency', 'percent'], true) && is_numeric($target)) {
            return [$path => [$mongoOp => (float) $target]];
        }

        // 文本中的数字按数值比较，转换失败和空值不能命中区间。
        if ($fieldType === 'text' && is_numeric($target)) {
            $numeric = ['$convert' => [
                'input' => '$'.$path, 'to' => 'double', 'onError' => null, 'onNull' => null,
            ]];
            return ['$expr' => ['$and' => [
                ['$ne' => [$numeric, null]],
                [$mongoOp => [$numeric, (float) $target]],
            ]]];
        }

        return [
            '$expr' => [
                $mongoOp => [
                    $this->comparableFieldExpr($path, $fieldType),
                    $this->comparableLiteralExpr($target, $fieldType),
                ],
            ],
        ];
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    private function buildBetweenCondition(string $path, array $values, string $fieldType): array
    {
        $start = $values[0] ?? '';
        $end = $values[1] ?? '';
        if ($start === '' && $end === '') {
            return [];
        }

        $parts = [];
        if ($start !== '') {
            $parts[] = $this->buildCompareCondition($path, $start, 'gte', $fieldType);
        }
        if ($end !== '') {
            $parts[] = $this->buildCompareCondition($path, $end, 'lte', $fieldType);
        }

        return count($parts) === 1 ? $parts[0] : ['$and' => $parts];
    }

    /**
     * 展示排序阶段：只对已取到的窗口内文档排序（取数窗口由 created_at/_id + $limit 决定）。
     *
     * @return list<array<string, mixed>>
     */
    private function buildSortStages(string $sortField, string $sortOrder, array $fieldTypes): array
    {
        if ($sortField === '') {
            // 未选展示排序时保持窗口取数序（上游已按 created_at/_id 排好）。
            return [];
        }

        $fieldType = $fieldTypes[$sortField] ?? 'text';
        // 数字字段历史上存过数字字符串，原值排序会按字典序且与数值分两段，统一转 double 再排
        $sortKey = in_array($fieldType, ['number', 'currency', 'percent'], true)
            ? ['$convert' => [
                'input' => '$root_values.'.$sortField, 'to' => 'double', 'onError' => null, 'onNull' => null,
            ]]
            : $this->normalizedFieldExpr('root_values.'.$sortField);

        return [
            ['$addFields' => [
                '__sort_key' => $sortKey,
            ]],
            ['$sort' => [
                '__sort_key' => $sortOrder === 'asc' ? 1 : -1,
                '_id' => 1,
            ]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function comparableFieldExpr(string $path, string $fieldType): array
    {
        if (in_array($fieldType, ['number', 'currency', 'percent'], true)) {
            return [
                '$convert' => [
                    'input' => '$'.$path,
                    'to' => 'double',
                    'onError' => 0,
                    'onNull' => 0,
                ],
            ];
        }

        return [
            '$convert' => [
                'input' => $this->normalizedFieldExpr($path),
                'to' => 'date',
                'onError' => new \stdClass,
                'onNull' => new \stdClass,
            ],
        ];
    }

    /**
     * @return array<string, mixed>|float|int|string
     */
    private function comparableLiteralExpr(string $target, string $fieldType): array|float|int|string
    {
        if (in_array($fieldType, ['number', 'currency', 'percent'], true) && is_numeric($target)) {
            return (float) $target;
        }

        $ts = strtotime($target);

        return $ts !== false ? ['$toDate' => $ts * 1000] : $target;
    }

    /**
     * @return list<string>
     */
    private function normalizeFilterValues(mixed $value): array
    {
        $list = is_array($value) ? $value : [$value];
        $out = [];
        foreach ($list as $item) {
            if ($item === null) {
                $out[] = '';
                continue;
            }
            if (is_scalar($item)) {
                $out[] = trim((string) $item);
            }
        }

        return $out;
    }
}
