<?php

namespace App\Domain\Forms;

use App\Infrastructure\Mongo\TenantMongoWriter;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use MongoDB\BSON\ObjectId;
use MongoDB\Driver\Manager;

/**
 * 表单实例按字段查询：在 Mongo 侧完成筛选/关键词/排序/分页，并施加表单发布数据权限。
 *
 * 与 {@see FormInstanceService::listInstances} 的区别：那条路径在 MySQL 索引表上分页，
 * 只能按 created_at 排序、无法按表单字段筛选；本服务直接在 Mongo 上按 root_values 查询。
 * 与 {@see FormDashboardQueryService} 的区别：那个是仪表盘展示态专用、刻意不套数据权限，
 * 本服务必须套（取数器是填报场景，可见范围要与数据管理列表一致）。
 *
 * 算子命名与前端取数器保持一致（ne / range / empty / not_empty / contains_any / contains_all），
 * 同时兼容后端历史命名（neq / between / is_empty / is_not_empty），避免调用方再做一层翻译。
 */
class FormInstanceQueryService
{
    private const STATUS_DELETED = 'deleted';

    /** 关键词与 contains 类算子的正则长度上限，防止构造出病态表达式。 */
    private const MAX_REGEX_INPUT_LENGTH = 128;

    public function __construct(
        private readonly TenantConnectionManager $connections,
        private readonly TenantMongoWriter $mongoWriter,
        private readonly AppObjectNames $appObjectNames,
    ) {}

    /**
     * 用单个入参数组而非长参数列表：本查询的可选维度较多，位置参数会迅速失控。
     *
     * @param  array{
     *   company_id: int,
     *   system_id: int,
     *   definition_id: int,
     *   field_ids?: list<string>,
     *   page?: int,
     *   per_page?: int,
     *   status?: string,
     *   sort_field?: string,
     *   sort_order?: string,
     *   filters?: list<array{fieldId: string, operator: string, value?: mixed, match_target?: 'raw'|'display'}>,
     *   filter_match_mode?: string,
     *   keyword?: string,
     *   keyword_field_ids?: list<string>,
     *   field_types?: array<string, string>,
     *   subform_specs?: list<array{container_code: string, container_field_id: string, value_keys: list<string>}>,
     *   with_subform_counts?: bool,
     *   with_status_counts?: bool,
     *   access?: array{can_read?: bool, created_by_user_ids?: list<int>|null}|null,
     * }  $input
     * @return array{
     *   items: list<array<string, mixed>>,
     *   pagination: array{page: int, per_page: int, total: int, last_page: int},
     *   status_counts?: array<string, int>
     * }
     */
    public function queryPage(array $input): array
    {
        $companyId = (int) $input['company_id'];
        $systemId = (int) $input['system_id'];
        $definitionId = (int) $input['definition_id'];
        $page = max(1, (int) ($input['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($input['per_page'] ?? 20)));
        $sortField = trim((string) ($input['sort_field'] ?? ''));
        $sortOrder = ($input['sort_order'] ?? '') === 'desc' ? 'desc' : 'asc';
        // 只接受非 deleted 的具体状态：deleted 由基础条件统一排除，不允许调用方指定
        $status = trim((string) ($input['status'] ?? ''));
        if ($status === self::STATUS_DELETED) {
            $status = '';
        }
        $withSubformCounts = (bool) ($input['with_subform_counts'] ?? false);
        $withStatusCounts = (bool) ($input['with_status_counts'] ?? false);
        $matchMode = ($input['filter_match_mode'] ?? 'all') === 'any' ? 'any' : 'all';
        $fieldTypes = is_array($input['field_types'] ?? null) ? $input['field_types'] : [];
        $fieldIds = $this->normalizeRootKeys($input['field_ids'] ?? []);
        $subformSpecs = $this->normalizeSubformSpecs($input['subform_specs'] ?? []);
        $access = is_array($input['access'] ?? null) ? $input['access'] : null;

        // 权限判定先于基础设施检查：无权访问不该依赖 Mongo 是否可用，也不必白跑一趟连接
        if ($access !== null && array_key_exists('can_read', $access) && $access['can_read'] === false) {
            return $this->emptyResult($page, $perPage, $withStatusCounts);
        }
        $accessMatch = $this->buildAccessMatch($access);
        if ($accessMatch === false) {
            return $this->emptyResult($page, $perPage, $withStatusCounts);
        }

        $this->assertTenantReady();

        $this->connections->configureMysql($companyId);
        $conn = TenantConnectionManager::MYSQL_CONNECTION;
        $dbName = $this->connections->tenantMysqlDatabaseName($companyId);
        $instancesColl = $this->appObjectNames->mongoFormInstances($systemId);

        try {
            $def = $this->resolveDefinition($conn, $systemId, $definitionId);
            $match = $this->buildBaseMatch(
                (int) ($def->system_id ?? 0),
                (int) ($def->column_id ?? 0)
            );

            if ($accessMatch !== []) {
                $match = ['$and' => [$match, $accessMatch]];
            }

            $filters = is_array($input['filters'] ?? null) ? $input['filters'] : [];
            $conditionMatch = $this->buildConditionMatch([
                'dbName' => $dbName,
                'systemId' => $systemId,
                'filters' => $filters,
                'matchMode' => $matchMode,
                'fieldTypes' => $fieldTypes,
                'subformSpecs' => $subformSpecs,
                'keyword' => trim((string) ($input['keyword'] ?? '')),
                'keywordFieldIds' => $this->normalizeRootKeys($input['keyword_field_ids'] ?? []),
                // 与列表同一次 definition_id 的 schema。百分比 contains 按这份显示配置生成表达式。
                'percentDisplays' => $this->percentDisplaysForFilters($dbName, $systemId, $def, $filters),
            ]);
            if ($conditionMatch === false) {
                return $this->emptyResult($page, $perPage, $withStatusCounts);
            }
            if ($conditionMatch !== []) {
                $match = ['$and' => [$match, $conditionMatch]];
            }

            // 状态过滤放进 facet 各分支、而不是顶层 $match：status_counts 要在「当前搜索条件下、
            // 跨各状态」计数，视图页签才能显示各自的条数；顶层就把状态滤掉的话统计不出来
            $statusStages = $status === '' ? [] : [['$match' => ['status' => $status]]];

            $facet = [
                'meta' => array_merge($statusStages, [['$count' => 'total']]),
                'items' => array_merge(
                    $statusStages,
                    $this->buildSortStages($sortField, $sortOrder, $fieldTypes),
                    [
                        ['$skip' => ($page - 1) * $perPage],
                        ['$limit' => $perPage],
                        ['$project' => [
                            '_id' => 1,
                            'definition_id' => 1,
                            'status' => 1,
                            'created_by' => 1,
                            'created_at' => 1,
                            'updated_at' => 1,
                            'root_values' => 1,
                        ]],
                    ]
                ),
            ];

            if ($withStatusCounts) {
                $facet['status_counts'] = [
                    ['$group' => ['_id' => '$status', 'n' => ['$sum' => 1]]],
                ];
            }

            $pipeline = [
                ['$match' => $match],
                ['$facet' => $facet],
            ];

            $agg = $this->mongoWriter->aggregate($dbName, $instancesColl, $pipeline);
            $bucket = is_array($agg[0] ?? null) ? $agg[0] : [];

            $meta = is_array($bucket['meta'] ?? null) ? $bucket['meta'] : [];
            $total = isset($meta[0]['total']) ? (int) $meta[0]['total'] : 0;

            [$items, $instanceIds] = $this->buildItems(
                is_array($bucket['items'] ?? null) ? $bucket['items'] : [],
                $fieldIds,
                $definitionId
            );

            if ($subformSpecs !== [] && $instanceIds !== []) {
                $this->attachSubformValues($items, $instanceIds, $dbName, $systemId, $subformSpecs);
            }

            if ($withSubformCounts && $instanceIds !== []) {
                $this->attachSubformCounts($items, $instanceIds, $dbName, $systemId);
            }

            if ($instanceIds !== []) {
                $this->attachIndexFields($items, $instanceIds, $conn, $systemId);
            }

            $result = [
                'items' => $items,
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'last_page' => max(1, (int) ceil($total / $perPage)),
                ],
            ];

            if ($withStatusCounts) {
                $result['status_counts'] = $this->buildStatusCounts(
                    is_array($bucket['status_counts'] ?? null) ? $bucket['status_counts'] : []
                );
            }

            return $result;
        } finally {
            DB::purge($conn);
        }
    }

    /**
     * @return array{items: list<array<string, mixed>>, pagination: array{page: int, per_page: int, total: int, last_page: int}, status_counts?: array<string, int>}
     */
    private function emptyResult(int $page, int $perPage, bool $withStatusCounts = false): array
    {
        $result = [
            'items' => [],
            'pagination' => ['page' => $page, 'per_page' => $perPage, 'total' => 0, 'last_page' => 1],
        ];

        // 声明要状态计数的调用方总能拿到这个键，空结果给空表，避免页签沿用上一次的数字
        if ($withStatusCounts) {
            $result['status_counts'] = [];
        }

        return $result;
    }

    /**
     * 发布数据权限 → Mongo 条件。返回 false 表示「可读创建人集合为空」，应强制空结果。
     *
     * 与 FormInstanceService::applyCreatedByAccessFilter 一一对应：
     * 未强制 / 无该键 / null（manage_all）都不限制创建人；空列表强制空；否则按 $in 限制。
     * 依赖实例文档里存了 created_by（见 FormInstanceService 写入主单处）。
     *
     * @param  array{can_read?: bool, created_by_user_ids?: list<int>|null}|null  $access
     * @return array<string, mixed>|false
     */
    private function buildAccessMatch(?array $access): array|false
    {
        if ($access === null || ! array_key_exists('created_by_user_ids', $access)) {
            return [];
        }
        $ids = $access['created_by_user_ids'];
        if ($ids === null) {
            return [];
        }
        $normalized = [];
        foreach (is_array($ids) ? $ids : [] as $id) {
            $intId = (int) $id;
            if ($intId > 0) {
                $normalized[] = $intId;
            }
        }
        $normalized = array_values(array_unique($normalized));
        if ($normalized === []) {
            return false;
        }

        return ['created_by' => ['$in' => $normalized]];
    }

    /**
     * 把筛选条件与关键词汇总成一个 Mongo 条件；无条件时返回空数组，必然空结果时返回 false。
     *
     * 子表条件先在子表行集合上查出命中的 instance_id，再作为 {_id: {$in: ...}} 参与合并，
     * 这样 all / any 两种匹配模式可以用同一套「条件片段 + $and / $or」表达，不必分叉。
     *
     * @param  array{
     *   dbName: string,
     *   systemId: int,
     *   filters: list<array<string, mixed>>,
     *   matchMode: string,
     *   fieldTypes: array<string, string>,
     *   subformSpecs: list<array{container_code: string, container_field_id: string, value_keys: list<string>}>,
     *   keyword: string,
     *   keywordFieldIds: list<string>,
     *   percentDisplays?: array<string, array{formatType: string, decimalEnabled: bool, precision: int}>,
     * }  $input
     * @return array<string, mixed>|false
     */
    private function buildConditionMatch(array $input): array|false
    {
        $parts = [];
        $percentDisplays = is_array($input['percentDisplays'] ?? null) ? $input['percentDisplays'] : [];

        [$rootFilters, $subformFilters] = $this->partitionFilters($input['filters']);

        foreach ($rootFilters as $filter) {
            $fieldId = trim((string) ($filter['fieldId'] ?? ''));
            $operator = $this->normalizeOperator((string) ($filter['operator'] ?? ''));
            if ($fieldId === '' || $operator === '') {
                continue;
            }
            $condition = $this->buildSingleCondition(
                'root_values.'.$fieldId,
                $operator,
                $filter['value'] ?? null,
                $input['fieldTypes'][$fieldId] ?? 'text',
                ($filter['match_target'] ?? 'raw') === 'display' ? ($percentDisplays[$fieldId] ?? null) : null
            );
            if ($condition !== []) {
                $parts[] = $condition;
            }
        }

        foreach ($this->groupSubformFilters($subformFilters, $input['subformSpecs']) as $group) {
            $ids = $this->findInstanceIdsMatchingSubformFilters(
                $input['dbName'],
                $input['systemId'],
                $group,
                $input['fieldTypes'],
                $percentDisplays
            );
            if ($ids === []) {
                // all 模式下任一子表条件无命中即全空；any 模式下这条分支恒假，跳过即可
                if ($input['matchMode'] === 'all') {
                    return false;
                }

                continue;
            }
            $oids = array_map(static fn (string $hex): ObjectId => new ObjectId($hex), $ids);
            $parts[] = ['_id' => ['$in' => $oids]];
        }

        $keywordCondition = $this->buildKeywordCondition(
            $input['keyword'],
            $input['keywordFieldIds'],
            $this->findInstanceIdsMatchingSubformKeyword(
                $input['dbName'],
                $input['systemId'],
                $input['keyword'],
                $input['subformSpecs']
            )
        );

        if ($parts === []) {
            return $keywordCondition;
        }

        $combined = count($parts) === 1
            ? $parts[0]
            : [($input['matchMode'] === 'any' ? '$or' : '$and') => $parts];

        // 关键词与筛选条件之间恒为「且」：搜索是在筛选结果里再缩小，不受 matchMode 影响
        return $keywordCondition === [] ? $combined : ['$and' => [$combined, $keywordCondition]];
    }

    /**
     * 关键词跨列 OR 搜索。筛选模型本身是条件片段的 and/or 合并，表达不了「任一显示列包含」，
     * 因此单独成一个 $or 条件。
     *
     * 子表列命中的实例以 id 集合的形式并入同一个 $or：搜索的语义是「这条记录里有没有」，
     * 命中子表任一行也算命中整条记录。
     *
     * @param  list<string>  $fieldIds
     * @param  list<string>  $subformHitIds
     * @return array<string, mixed>
     */
    private function buildKeywordCondition(string $keyword, array $fieldIds, array $subformHitIds = []): array
    {
        if ($keyword === '') {
            return [];
        }
        $regex = $this->buildSafeRegex($keyword);

        $parts = [];
        if ($regex !== null) {
            foreach ($fieldIds as $fieldId) {
                $parts[] = [
                    '$expr' => [
                        '$regexMatch' => [
                            'input' => $this->normalizedFieldExpr('root_values.'.$fieldId),
                            'regex' => $regex,
                            'options' => 'i',
                        ],
                    ],
                ];
            }
        }

        if ($subformHitIds !== []) {
            $parts[] = ['_id' => ['$in' => array_map(
                static fn (string $hex): ObjectId => new ObjectId($hex),
                $subformHitIds
            )]];
        }

        if ($parts === []) {
            return [];
        }

        return count($parts) === 1 ? $parts[0] : ['$or' => $parts];
    }

    /**
     * 关键词在子表列上的命中：返回命中实例的 id 集合。
     *
     * 客户端逐条判定时搜索的是整张展示表（含子表单元格），改成服务端后若只搜主表列，
     * 子表列就会悄悄搜不到，因此这里补上子表行的匹配。
     *
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $specs
     * @return list<string>
     */
    private function findInstanceIdsMatchingSubformKeyword(
        string $dbName,
        int $systemId,
        string $keyword,
        array $specs
    ): array {
        if ($keyword === '' || $specs === []) {
            return [];
        }
        $regex = $this->buildSafeRegex($keyword);
        if ($regex === null) {
            return [];
        }

        $orParts = [];
        foreach ($specs as $spec) {
            foreach ($spec['value_keys'] as $valueKey) {
                $orParts[] = ['$and' => [
                    ['subform_field_id' => $spec['container_field_id']],
                    ['$expr' => ['$regexMatch' => [
                        'input' => $this->normalizedFieldExpr('values.'.$valueKey),
                        'regex' => $regex,
                        'options' => 'i',
                    ]]],
                ]];
            }
        }
        if ($orParts === []) {
            return [];
        }

        $docs = $this->mongoWriter->aggregate($dbName, $this->appObjectNames->mongoFormInstanceLines($systemId), [
            ['$match' => count($orParts) === 1 ? $orParts[0] : ['$or' => $orParts]],
            ['$group' => ['_id' => '$instance_id']],
        ]);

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
     * 转义为可安全下发的正则；超长直接放弃该条件（返回 null）而不是构造病态表达式。
     */
    private function buildSafeRegex(string $raw): ?string
    {
        if ($raw === '' || mb_strlen($raw) > self::MAX_REGEX_INPUT_LENGTH) {
            return null;
        }

        // 不传定界符：Mongo 的 regex 不使用 PHP 定界符语义，多转义一个 / 只是噪音
        return preg_quote($raw);
    }

    /**
     * 前端算子命名为准，兼容后端历史命名。
     */
    private function normalizeOperator(string $operator): string
    {
        return match (trim($operator)) {
            'neq' => 'ne',
            'between' => 'range',
            'is_empty' => 'empty',
            'is_not_empty' => 'not_empty',
            default => trim($operator),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSingleCondition(
        string $path,
        string $operator,
        mixed $value,
        string $fieldType,
        ?array $percentDisplay = null
    ): array {
        $values = $this->normalizeFilterValues($value);

        return match ($operator) {
            'empty' => ['$or' => [
                [$path => ['$exists' => false]],
                [$path => null],
                [$path => ''],
                [$path => []],
            ]],
            'not_empty' => ['$and' => [
                [$path => ['$exists' => true]],
                [$path => ['$nin' => [null, '', []]]],
            ]],
            'eq', 'in' => $this->isIdentityFieldType($fieldType)
                ? $this->buildIdentityAnyCondition($path, $values, true)
                : $this->buildInCondition($path, $values),
            // 与前端一致：字段缺失/为空时「不等于某值」判为真，故用 $nor 取反整条 in 条件
            'ne', 'not_in' => $values === [] ? [] : ['$nor' => [
                $this->isIdentityFieldType($fieldType)
                    ? $this->buildIdentityAnyCondition($path, $values, true)
                    : $this->buildInCondition($path, $values),
            ]],
            'contains' => $this->buildTextContainsCondition($path, $values[0] ?? '', false, $percentDisplay),
            'not_contains' => $this->buildTextContainsCondition($path, $values[0] ?? '', true, $percentDisplay),
            'contains_any' => $this->isIdentityFieldType($fieldType)
                ? $this->buildIdentityAnyCondition($path, $values, false)
                : $this->buildSetCondition($path, $values, false),
            'contains_all' => $this->isIdentityFieldType($fieldType)
                ? $this->buildIdentityAllCondition($path, $values)
                : $this->buildSetCondition($path, $values, true),
            'gt', 'gte', 'lt', 'lte' => $this->buildCompareCondition($path, $values[0] ?? '', $operator, $fieldType),
            'range' => $fieldType === 'date_range'
                ? $this->buildDateRangeOverlapCondition($path, $values)
                : $this->buildRangeCondition($path, $values, $fieldType),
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

        // 三路兜底：标量直接命中、数组字段用 elemMatch、其余用归一化字符串比对
        return ['$or' => [
            [$path => ['$in' => $values]],
            [$path => ['$elemMatch' => ['$in' => $values]]],
            ['$expr' => ['$in' => [$this->normalizedFieldExpr($path), $values]]],
        ]];
    }

    private function isIdentityFieldType(string $fieldType): bool
    {
        return in_array($fieldType, ['member', 'department'], true);
    }

    /**
     * 成员、部门按 id 相等。名称整段相等只兜住没有 id 的旧值和手写文本。
     * id 用 $convert 转成字符串，避免数字 id 与字符串 id 对不上。
     *
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    private function buildIdentityAnyCondition(string $path, array $values, bool $matchWhenEmpty): array
    {
        $tokens = $this->cleanIdentityTokens($values);
        if ($tokens === []) {
            return $matchWhenEmpty ? [$path => ['$exists' => true]] : [];
        }

        return ['$expr' => ['$gt' => [
            ['$size' => ['$setIntersection' => [$this->identityKeysExpr($path), $tokens]]],
            0,
        ]]];
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    private function buildIdentityAllCondition(string $path, array $values): array
    {
        $tokens = $this->cleanIdentityTokens($values);
        if ($tokens === []) {
            return [];
        }

        return ['$expr' => ['$setIsSubset' => [$tokens, $this->identityKeysExpr($path)]]];
    }

    /**
     * @param  list<string>  $values
     * @return list<string>
     */
    private function cleanIdentityTokens(array $values): array
    {
        $tokens = [];
        foreach ($values as $value) {
            $token = trim($value);
            if ($token !== '') {
                $tokens[] = $token;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * 一条成员/部门值能被命中的词：对象取出 id 与 name，标量转成字符串。
     *
     * @return array<string, mixed>
     */
    private function identityKeysExpr(string $path): array
    {
        return ['$let' => [
            'vars' => ['raw' => '$'.$path],
            'in' => ['$cond' => [
                ['$isArray' => '$$raw'],
                ['$reduce' => [
                    'input' => '$$raw',
                    'initialValue' => [],
                    'in' => ['$concatArrays' => ['$$value', $this->identityKeysOfOneExpr('$$this')]],
                ]],
                $this->identityKeysOfOneExpr('$$raw'),
            ]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private function identityKeysOfOneExpr(string $expr): array
    {
        return ['$let' => [
            'vars' => ['one' => $expr],
            'in' => ['$filter' => [
                'input' => ['$cond' => [
                    ['$eq' => [['$type' => '$$one'], 'object']],
                    [
                        $this->convertToString('$$one.id'),
                        $this->convertToString('$$one.name'),
                    ],
                    [$this->convertToString('$$one')],
                ]],
                'as' => 'part',
                'cond' => ['$ne' => ['$$part', '']],
            ]],
        ]];
    }

    /**
     * 多值字段的集合语义：contains_any 命中任一，contains_all 需全部命中。
     *
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    private function buildSetCondition(string $path, array $values, bool $requireAll): array
    {
        $values = array_values(array_filter($values, static fn (string $v): bool => $v !== ''));
        if ($values === []) {
            return [];
        }

        $parts = [];
        foreach ($values as $value) {
            $regex = $this->buildSafeRegex($value);
            $parts[] = ['$or' => array_values(array_filter([
                [$path => $value],
                [$path => ['$elemMatch' => ['$eq' => $value]]],
                // 多值字段也可能被存成逗号串。这里必须按整段 token 比而不是裸子串，
                // 否则「包含 a」会误命中 abc，与前端的 token 相等语义不一致。
                $regex === null ? null : ['$expr' => ['$regexMatch' => [
                    'input' => $this->normalizedFieldExpr($path),
                    'regex' => '(^|,\s*)'.$regex.'(\s*,|$)',
                    'options' => 'i',
                ]]],
            ]))];
        }

        if (count($parts) === 1) {
            return $parts[0];
        }

        return [$requireAll ? '$and' : '$or' => $parts];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRegexCondition(string $path, string $target, bool $negate): array
    {
        return $this->buildRegexOnExpr($this->normalizedFieldExpr($path), $target, $negate);
    }

    /**
     * 百分比字段的 contains 作用在列表显示文本上；其他字段仍按原值字符串包含。
     *
     * @param  array{formatType?: string, decimalEnabled?: bool, precision?: int}|null  $percentDisplay
     * @return array<string, mixed>
     */
    private function buildTextContainsCondition(string $path, string $target, bool $negate, ?array $percentDisplay): array
    {
        if (is_array($percentDisplay) && ($percentDisplay['formatType'] ?? '') === 'percent') {
            return $this->buildRegexOnExpr(PercentDisplayText::mongoExpr($path, $percentDisplay), $target, $negate);
        }

        return $this->buildRegexCondition($path, $target, $negate);
    }

    /**
     * @param  array<string, mixed>  $inputExpr
     * @return array<string, mixed>
     */
    private function buildRegexOnExpr(array $inputExpr, string $target, bool $negate): array
    {
        $regex = $this->buildSafeRegex($target);
        if ($regex === null) {
            return [];
        }
        $match = ['$regexMatch' => [
            'input' => $inputExpr,
            'regex' => $regex,
            'options' => 'i',
        ]];

        return ['$expr' => $negate ? ['$not' => [$match]] : $match];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCompareCondition(string $path, string $target, string $operator, string $fieldType): array
    {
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

        if ($this->isNumericFieldType($fieldType) && is_numeric($target)) {
            return [$path => [$mongoOp => (float) $target]];
        }

        return ['$expr' => [$mongoOp => [
            $this->comparableFieldExpr($path, $fieldType),
            $this->comparableLiteralExpr($target, $fieldType),
        ]]];
    }

    /**
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    private function buildRangeCondition(string $path, array $values, string $fieldType): array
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
        $parts = array_values(array_filter($parts, static fn (array $p): bool => $p !== []));

        if ($parts === []) {
            return [];
        }

        return count($parts) === 1 ? $parts[0] : ['$and' => $parts];
    }

    /**
     * 日期范围字段存的是 [开始, 结束]，按两段区间相交命中：
     * 记录结束不早于搜索开始，且记录开始不晚于搜索结束。
     * 整个数组拼成一段文本再转日期必然失败，所以首尾分别取值、分别转换。
     * 转不动的一端视为不命中，避免只填一端时把无效值放进来。
     *
     * @param  list<string>  $values
     * @return array<string, mixed>
     */
    private function buildDateRangeOverlapCondition(string $path, array $values): array
    {
        $start = $values[0] ?? '';
        $end = $values[1] ?? '';
        if ($start === '' && $end === '') {
            return [];
        }
        // 搜索端点不是日期时，按文本和日期比较会恒真或恒假，直接判为不命中
        foreach ([$start, $end] as $bound) {
            if ($bound !== '' && strtotime($bound) === false) {
                return ['$expr' => ['$literal' => false]];
            }
        }

        $parts = [];
        if ($start !== '') {
            $parts[] = $this->dateBoundExpr($this->dateRangeEdgeExpr($path, -1), '$gte', $start);
        }
        if ($end !== '') {
            $parts[] = $this->dateBoundExpr($this->dateRangeEdgeExpr($path, 0), '$lte', $end);
        }

        return ['$expr' => count($parts) === 1 ? $parts[0] : ['$and' => $parts]];
    }

    /**
     * 取日期范围的一端并转日期：0 为开始，-1 为结束。单值旧数据首尾是同一个值。
     *
     * @return array<string, mixed>
     */
    private function dateRangeEdgeExpr(string $path, int $index): array
    {
        $raw = '$'.$path;

        return ['$convert' => [
            'input' => ['$cond' => [
                ['$isArray' => $raw],
                ['$arrayElemAt' => [$raw, $index]],
                $raw,
            ]],
            'to' => 'date',
            'onError' => null,
            'onNull' => null,
        ]];
    }

    /**
     * null 在比较里小于任何日期，$lte 会把它放进来，所以先排除转不动的值。
     *
     * @param  array<string, mixed>  $edgeExpr
     * @return array<string, mixed>
     */
    private function dateBoundExpr(array $edgeExpr, string $mongoOp, string $target): array
    {
        return ['$and' => [
            ['$ne' => [$edgeExpr, null]],
            [$mongoOp => [$edgeExpr, $this->comparableLiteralExpr($target, 'date_range')]],
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildSortStages(string $sortField, string $sortOrder, array $fieldTypes): array
    {
        $direction = $sortOrder === 'asc' ? 1 : -1;

        // 默认按 _id 倒序：ObjectId 单调递增，等价于「最新在前」，且能直接吃到 idx_form_inst_scope
        if ($sortField === '') {
            return [['$sort' => ['_id' => -1]]];
        }

        // 数字字段历史上存过数字字符串，原值排序会按字典序且与数值分两段，统一转 double 再排
        $sortKey = $this->isNumericFieldType($fieldTypes[$sortField] ?? 'text')
            ? $this->numericSortExpr('root_values.'.$sortField)
            : $this->normalizedFieldExpr('root_values.'.$sortField);

        // 文本/数组字段先归一化成可比字符串，再排序；_id 兜底保证分页稳定，避免跨页重复或漏行。
        // 空值恒排最后、不随升降序翻转：null 与空串在升序里天然排最前，所以先按是否为空分组。
        return [
            ['$addFields' => ['__sort_key' => $sortKey]],
            ['$addFields' => ['__sort_empty' => ['$cond' => [
                ['$in' => [['$ifNull' => ['$__sort_key', null]], [null, '']]],
                1,
                0,
            ]]]],
            ['$sort' => ['__sort_empty' => 1, '__sort_key' => $direction, '_id' => 1]],
            ['$project' => ['__sort_key' => 0, '__sort_empty' => 0]],
        ];
    }

    /**
     * 组装返回项，形状对齐 FormInstanceService::listInstances，便于调用方复用既有解析。
     *
     * @param  list<mixed>  $rawItems
     * @param  list<string>  $fieldIds
     * @return array{0: list<array<string, mixed>>, 1: list<string>}
     */
    private function buildItems(array $rawItems, array $fieldIds, int $definitionId): array
    {
        $items = [];
        $instanceIds = [];

        foreach ($rawItems as $doc) {
            if (! is_array($doc)) {
                continue;
            }
            $root = is_array($doc['root_values'] ?? null) ? $doc['root_values'] : [];
            $rootValues = [];
            // 只回传调用方声明需要的字段；不声明则原样返回
            foreach ($fieldIds === [] ? array_keys($root) : $fieldIds as $fieldId) {
                if (array_key_exists($fieldId, $root)) {
                    $rootValues[$fieldId] = $root[$fieldId];
                }
            }

            $instanceId = $this->normalizeObjectIdHex($doc['_id'] ?? null);
            $instanceIds[] = $instanceId;
            $items[] = [
                // index_id / created_at / updated_at 由 attachIndexFields 从 MySQL 索引表补齐，
                // 这里先占位，保证形状稳定：索引表缺失时调用方拿到空值而不是缺键
                'index_id' => 0,
                'mongo_instance_id' => $instanceId,
                'definition_id' => (int) ($doc['definition_id'] ?? $definitionId),
                'status' => (string) ($doc['status'] ?? ''),
                'created_by' => (int) ($doc['created_by'] ?? 0),
                'created_at' => null,
                'updated_at' => null,
                'root_values' => $rootValues,
                'subforms' => [],
                'subform_values' => [],
            ];
        }

        return [$items, $instanceIds];
    }

    /**
     * 一次性把当页实例的子表行取回并按 subform_field_id 归位，避免调用方逐条请求详情。
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $instanceIds
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $specs
     */
    private function attachSubformValues(
        array &$items,
        array $instanceIds,
        string $dbName,
        int $systemId,
        array $specs
    ): void {
        $oids = [];
        foreach ($instanceIds as $hex) {
            if ($hex !== '') {
                $oids[] = new ObjectId($hex);
            }
        }
        if ($oids === []) {
            return;
        }

        $specByFieldId = [];
        foreach ($specs as $spec) {
            $specByFieldId[$spec['container_field_id']] = $spec;
        }

        $lines = $this->mongoWriter->aggregate($dbName, $this->appObjectNames->mongoFormInstanceLines($systemId), [
            ['$match' => [
                'instance_id' => ['$in' => $oids],
                'subform_field_id' => ['$in' => array_keys($specByFieldId)],
            ]],
            ['$sort' => ['line_no' => 1]],
            ['$project' => ['_id' => 0, 'instance_id' => 1, 'subform_field_id' => 1, 'values' => 1]],
        ]);

        $grouped = [];
        foreach ($lines as $line) {
            if (! is_array($line)) {
                continue;
            }
            $instanceId = $this->normalizeObjectIdHex($line['instance_id'] ?? null);
            $fieldId = trim((string) ($line['subform_field_id'] ?? ''));
            if ($instanceId === '' || ! isset($specByFieldId[$fieldId])) {
                continue;
            }
            $values = is_array($line['values'] ?? null) ? $line['values'] : [];
            $row = [];
            foreach ($specByFieldId[$fieldId]['value_keys'] as $key) {
                if (array_key_exists($key, $values)) {
                    $row[$key] = $values[$key];
                }
            }
            $grouped[$instanceId][$fieldId][] = $row;
        }

        foreach ($items as $index => $item) {
            $instanceId = (string) ($item['mongo_instance_id'] ?? '');
            $items[$index]['subform_values'] = $grouped[$instanceId] ?? [];
        }
    }

    /**
     * 统计当页各实例的子表行数，形状对齐 listInstances 的 subforms 字段。
     *
     * 与 attachSubformValues 的分工：那个按 specs 取具体行值（调用方要展示子表内容），
     * 这个只要行数（列表页展示「N 行」，不关心行内容）。两者可独立使用。
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $instanceIds
     */
    private function attachSubformCounts(
        array &$items,
        array $instanceIds,
        string $dbName,
        int $systemId
    ): void {
        $oids = [];
        foreach ($instanceIds as $hex) {
            if ($hex !== '') {
                $oids[] = new ObjectId($hex);
            }
        }
        if ($oids === []) {
            return;
        }

        $agg = $this->mongoWriter->aggregate($dbName, $this->appObjectNames->mongoFormInstanceLines($systemId), [
            ['$match' => ['instance_id' => ['$in' => $oids]]],
            ['$group' => [
                '_id' => ['i' => '$instance_id', 's' => '$subform_field_id'],
                'line_count' => ['$sum' => 1],
            ]],
        ]);

        $counts = [];
        foreach ($agg as $row) {
            $idPart = is_array($row) ? ($row['_id'] ?? null) : null;
            if (! is_array($idPart)) {
                continue;
            }
            $instanceId = $this->normalizeObjectIdHex($idPart['i'] ?? null);
            $fieldId = trim((string) ($idPart['s'] ?? ''));
            if ($instanceId === '' || $fieldId === '') {
                continue;
            }
            $counts[$instanceId][$fieldId] = ['line_count' => (int) ($row['line_count'] ?? 0)];
        }

        foreach ($items as $index => $item) {
            $instanceId = (string) ($item['mongo_instance_id'] ?? '');
            $items[$index]['subforms'] = $counts[$instanceId] ?? [];
        }
    }

    /**
     * 从 MySQL 索引表补 index_id 与时间戳。
     *
     * 这几个字段只存在于索引表：本服务在 Mongo 上分页，拿不到它们，而数据管理列表要用
     * index_id 做行标识、用 created_at 展示创建时间。按 mongo_instance_id 回查一次即可，
     * 行数以当页为界，且 idx_fii_mongo_* 索引现成。
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<string>  $instanceIds
     */
    private function attachIndexFields(
        array &$items,
        array $instanceIds,
        string $conn,
        int $systemId
    ): void {
        $table = $this->appObjectNames->formInstancesIndex($systemId);

        // 索引表由写入路径按需建表，读路径不建：表还不存在时留空值，不因此让查询失败
        if (! Schema::connection($conn)->hasTable($table)) {
            return;
        }

        $hexes = array_values(array_filter($instanceIds, static fn (string $hex): bool => $hex !== ''));
        if ($hexes === []) {
            return;
        }

        $rows = DB::connection($conn)->table($table)
            ->whereIn('mongo_instance_id', $hexes)
            ->get(['id', 'mongo_instance_id', 'created_at', 'updated_at']);

        $byInstance = [];
        foreach ($rows as $row) {
            $hex = (string) ($row->mongo_instance_id ?? '');
            if ($hex !== '') {
                $byInstance[$hex] = $row;
            }
        }

        foreach ($items as $index => $item) {
            $row = $byInstance[(string) ($item['mongo_instance_id'] ?? '')] ?? null;
            if ($row === null) {
                continue;
            }
            $items[$index]['index_id'] = (int) ($row->id ?? 0);
            $items[$index]['created_at'] = $this->formatMysqlDatetime($row->created_at ?? null);
            $items[$index]['updated_at'] = $this->formatMysqlDatetime($row->updated_at ?? null);
        }
    }

    /**
     * 把 $group 出来的状态分桶整理成 status => 条数。
     *
     * @param  list<mixed>  $rawCounts
     * @return array<string, int>
     */
    private function buildStatusCounts(array $rawCounts): array
    {
        $counts = [];
        foreach ($rawCounts as $row) {
            if (! is_array($row)) {
                continue;
            }
            $status = trim((string) ($row['_id'] ?? ''));
            if ($status === '') {
                continue;
            }
            $counts[$status] = (int) ($row['n'] ?? 0);
        }

        return $counts;
    }

    /**
     * 与 FormInstanceService::formatMysqlDatetime 同语义：统一输出 ISO 8601，解析失败给 null。
     */
    private function formatMysqlDatetime(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        try {
            if ($value instanceof \DateTimeInterface) {
                return $value->format('c');
            }

            return \Carbon\Carbon::parse((string) $value)->format('c');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $filters
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>}
     */
    private function partitionFilters(array $filters): array
    {
        $root = [];
        $subform = [];
        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            $fieldId = trim((string) ($filter['fieldId'] ?? ''));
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
     * 子表条件按容器分组：fieldId 形如 {container_code}.{value_key}，容器必须在 subform_specs 中。
     *
     * @param  list<array<string, mixed>>  $subformFilters
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $specs
     * @return list<array{container_field_id: string, filters: list<array{value_key: string, operator: string, value: mixed, dotted: string, match_target: string}>}>
     */
    private function groupSubformFilters(array $subformFilters, array $specs): array
    {
        $specByCode = [];
        foreach ($specs as $spec) {
            $specByCode[$spec['container_code']] = $spec;
        }

        $grouped = [];
        foreach ($subformFilters as $filter) {
            $fieldId = trim((string) ($filter['fieldId'] ?? ''));
            [$containerCode, $valueKey] = array_pad(explode('.', $fieldId, 2), 2, '');
            $spec = $specByCode[$containerCode] ?? null;
            if ($spec === null || $valueKey === '' || str_contains($valueKey, '.')) {
                continue;
            }
            $operator = $this->normalizeOperator((string) ($filter['operator'] ?? ''));
            if ($operator === '') {
                continue;
            }
            $grouped[$containerCode]['container_field_id'] = $spec['container_field_id'];
            $grouped[$containerCode]['filters'][] = [
                'value_key' => $valueKey,
                'operator' => $operator,
                'value' => $filter['value'] ?? null,
                'dotted' => $fieldId,
                'match_target' => $filter['match_target'] ?? 'raw',
            ];
        }

        return array_values(array_filter(
            $grouped,
            static fn (array $group): bool => ($group['filters'] ?? []) !== []
        ));
    }

    /**
     * 在子表行集合上求出命中条件的 instance_id。
     *
     * 语义为「存在任一行同时满足该容器下的全部条件」，与前端逐条判定候选记录的结果一致。
     *
     * @param  array{container_field_id: string, filters: list<array{value_key: string, operator: string, value: mixed, dotted: string, match_target: string}>}  $group
     * @param  array<string, string>  $fieldTypes
     * @param  array<string, array{formatType: string, decimalEnabled: bool, precision: int}>  $percentDisplays
     * @return list<string>
     */
    private function findInstanceIdsMatchingSubformFilters(
        string $dbName,
        int $systemId,
        array $group,
        array $fieldTypes,
        array $percentDisplays = []
    ): array {
        $parts = [];
        foreach ($group['filters'] as $filter) {
            $condition = $this->buildSingleCondition(
                'values.'.$filter['value_key'],
                $filter['operator'],
                $filter['value'],
                $fieldTypes[$filter['dotted']] ?? ($fieldTypes[$filter['value_key']] ?? 'text'),
                ($filter['match_target'] ?? 'raw') === 'display' ? ($percentDisplays[$filter['value_key']] ?? null) : null
            );
            if ($condition !== []) {
                $parts[] = $condition;
            }
        }
        if ($parts === []) {
            return [];
        }

        $docs = $this->mongoWriter->aggregate($dbName, $this->appObjectNames->mongoFormInstanceLines($systemId), [
            ['$match' => ['$and' => array_merge(
                [['subform_field_id' => $group['container_field_id']]],
                $parts
            )]],
            ['$group' => ['_id' => '$instance_id']],
        ]);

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
     * 数组字段拼成串、标量转字符串，用于文本比较与排序。
     *
     * 分隔符固定为「逗号 + 空格」，与前端 normalizeCompareValue 的 join(', ') 一致：
     * 否则同一个多值字段在服务端与客户端求值时，contains / eq 的结果会不一样。
     *
     * @return array<string, mixed>
     */
    private function normalizedFieldExpr(string $path): array
    {
        return ['$let' => [
            'vars' => ['raw' => '$'.$path],
            'in' => ['$cond' => [
                ['$isArray' => '$$raw'],
                ['$reduce' => [
                    'input' => '$$raw',
                    'initialValue' => '',
                    'in' => ['$cond' => [
                        ['$eq' => ['$$value', '']],
                        $this->toStringExpr('$$this'),
                        ['$concat' => ['$$value', ', ', $this->toStringExpr('$$this')]],
                    ]],
                ]],
                $this->toStringExpr('$$raw'),
            ]],
        ]];
    }

    /**
     * 转字符串，转不动的一律当空串。
     *
     * 不能用 $toString：成员、部门、select_data、附件这类字段存的是对象或对象数组，
     * $toString 遇到 object 会抛「Unsupported conversion from object to string」，
     * 整条聚合随之失败。这些字段就在关键词搜索的列范围里，一旦掺进来，
     * 整个查询报错而不是「这列匹配不上」。
     *
     * 对象取 name：成员与部门列在列表里展示的就是 name（见前端 formatOrgApiValueForTable），
     * 取它才能让「搜成员姓名」与页面所见一致；没有 name 的对象退化为空串。
     *
     * @param  string  $expr  字段引用或变量引用（如 '$$raw'）
     * @return array<string, mixed>
     */
    private function toStringExpr(string $expr): array
    {
        return ['$let' => [
            'vars' => ['one' => $expr],
            'in' => ['$cond' => [
                ['$eq' => [['$type' => '$$one'], 'object']],
                $this->convertToString('$$one.name'),
                $this->convertToString('$$one'),
            ]],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private function convertToString(string $expr): array
    {
        return ['$convert' => [
            'input' => $expr,
            'to' => 'string',
            'onError' => '',
            'onNull' => '',
        ]];
    }

    /**
     * 大小比较按字段类型分三路：数值转 double、日期转 date、其余按字符串。
     *
     * 文本类型本不该拿到 gt/lt（前端算子矩阵只给数字与日期），但兜住这一路，
     * 免得脏配置把文本硬塞进日期转换后得出莫名其妙的结果。
     *
     * @return array<string, mixed>|string
     */
    private function comparableFieldExpr(string $path, string $fieldType): array|string
    {
        if ($this->isNumericFieldType($fieldType)) {
            return ['$convert' => ['input' => '$'.$path, 'to' => 'double', 'onError' => 0, 'onNull' => 0]];
        }

        if ($this->isDateFieldType($fieldType)) {
            // onError/onNull 给空对象：BSON 里 object 排在所有标量之后，转不动的文档自然落在区间外
            return ['$convert' => [
                'input' => $this->normalizedFieldExpr($path),
                'to' => 'date',
                'onError' => new \stdClass,
                'onNull' => new \stdClass,
            ]];
        }

        return $this->normalizedFieldExpr($path);
    }

    /**
     * 排序用的数值表达式：空值与非数字转为 null，升序排最前、降序排最后。
     *
     * @return array<string, mixed>
     */
    private function numericSortExpr(string $path): array
    {
        return ['$convert' => ['input' => '$'.$path, 'to' => 'double', 'onError' => null, 'onNull' => null]];
    }

    private function comparableLiteralExpr(string $target, string $fieldType): array|float|string
    {
        if ($this->isNumericFieldType($fieldType) && is_numeric($target)) {
            return (float) $target;
        }

        if ($this->isDateFieldType($fieldType)) {
            $ts = strtotime($target);

            return $ts !== false ? ['$toDate' => $ts * 1000] : $target;
        }

        return $target;
    }

    private function isNumericFieldType(string $fieldType): bool
    {
        return in_array($fieldType, ['number', 'currency', 'percent'], true);
    }

    private function isDateFieldType(string $fieldType): bool
    {
        return in_array($fieldType, ['date', 'datetime', 'date_time', 'date_range'], true);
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
            } elseif (is_scalar($item)) {
                $out[] = trim((string) $item);
            }
        }

        return $out;
    }

    /**
     * 主表字段键：不允许带点（点号是子表路径的分隔符）。
     *
     * @return list<string>
     */
    private function normalizeRootKeys(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            if (! is_string($item)) {
                continue;
            }
            $key = trim($item);
            if ($key !== '' && ! str_contains($key, '.')) {
                $out[] = $key;
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @return list<array{container_code: string, container_field_id: string, value_keys: list<string>}>
     */
    private function normalizeSubformSpecs(mixed $raw): array
    {
        $out = [];
        $seen = [];
        foreach (is_array($raw) ? $raw : [] as $spec) {
            if (! is_array($spec)) {
                continue;
            }
            $code = trim((string) ($spec['container_code'] ?? ''));
            $fieldId = trim((string) ($spec['container_field_id'] ?? ''));
            if ($code === '' || $fieldId === '' || isset($seen[$code])) {
                continue;
            }
            $keys = $this->normalizeRootKeys($spec['value_keys'] ?? []);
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

    private function assertTenantReady(): void
    {
        if (! config('tenant.enabled')) {
            throw new \RuntimeException('tenant mode disabled for this service');
        }
        if (! (bool) config('tenant.mongodb_enabled', true) || ! class_exists(Manager::class)) {
            throw new \RuntimeException('mongodb extension not installed or mongodb disabled');
        }
    }

    /**
     * 只在显式 display 的 contains / not_contains 出现时读取字段配置；旧请求默认 raw。
     * 定义行就是请求里的 definition_id，与列表 getFormDefinitionSchema 返回的是同一条，不另选历史版本。
     * 读到的字段不是百分比时返回空映射，调用方继续按原值匹配。
     * 定义缺少 mongo id、文档不存在、字段列表不是数组，或读取抛错时直接失败，避免把百分比误当成普通数字。
     *
     * @param  list<array<string, mixed>>  $filters
     * @return array<string, array{formatType: string, decimalEnabled: bool, precision: int}>
     */
    private function percentDisplaysForFilters(string $dbName, int $systemId, object $definition, array $filters): array
    {
        $needsDisplay = false;
        foreach ($filters as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            $operator = $this->normalizeOperator((string) ($filter['operator'] ?? ''));
            if (($filter['match_target'] ?? 'raw') === 'display' && ($operator === 'contains' || $operator === 'not_contains')) {
                $needsDisplay = true;
                break;
            }
        }
        if (! $needsDisplay) {
            return [];
        }

        $mongoId = trim((string) ($definition->mongo_object_id ?? ''));
        if ($mongoId === '') {
            throw new \RuntimeException('definition missing mongo_object_id');
        }

        try {
            $doc = $this->mongoWriter->findOneById($dbName, $this->appObjectNames->mongoFormSchemas($systemId), $mongoId);
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            if (in_array($message, [
                'mongodb extension not installed',
                'mongodb extension not installed or mongodb disabled',
                'tenant mode disabled for this service',
            ], true)) {
                throw $e instanceof \RuntimeException ? $e : new \RuntimeException($message, 0, $e);
            }

            throw new \RuntimeException('percent display schema unavailable', 0, $e);
        }
        if ($doc === null) {
            throw new \RuntimeException('schema not found');
        }
        $schema = $doc['schema'] ?? null;
        $fieldSchema = is_array($schema) ? ($schema['fieldSchema'] ?? null) : null;
        if (! is_array($fieldSchema)) {
            throw new \RuntimeException('schema fieldSchema must be an array');
        }

        return PercentDisplayText::indexFromFieldSchema($fieldSchema);
    }

    private function resolveDefinition(string $conn, int $systemId, int $definitionId): object
    {
        $def = DB::connection($conn)
            ->table($this->appObjectNames->formDefinitions($systemId))
            ->where('id', $definitionId)
            ->first();
        if ($def === null) {
            throw new \InvalidArgumentException('definition_id not found');
        }

        return $def;
    }

    /**
     * 按栏目作用域取实例，不钉死 definition_id：表单每次保存生成新 definition，
     * 历史实例仍挂旧 definition_id（与数据管理列表一致）。
     *
     * @return array<string, mixed>
     */
    private function buildBaseMatch(int $systemId, int $columnId): array
    {
        return [
            'system_id' => $systemId,
            'column_id' => $columnId,
            'status' => ['$ne' => self::STATUS_DELETED],
        ];
    }
}
