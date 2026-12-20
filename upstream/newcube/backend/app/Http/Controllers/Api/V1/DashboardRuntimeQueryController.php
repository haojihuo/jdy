<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 仪表盘展示态运行时查询：校验仪表盘「查看」权限后，按已发布 Schema 绑定向 forms 取数。
 *
 * jdy2-xj：明细、字段选项一律按查看人的数据权限；汇总按看板自己的「统计范围」设置（见 App\Support\Jdy2\DashboardAccess）。
 *
 * POST /api/v1/system-apps/{systemAppId}/columns/{columnId}/dashboard/runtime-query
 */
class DashboardRuntimeQueryController extends Controller
{
    private const PAGE_SIZE = 100;

    private const MAX_PAGES = 200;

    /** 数据工厂数据源 ID 前缀：data_factory:{flowId} */
    private const DATA_FACTORY_PREFIX = 'data_factory:';

    /** 数据工厂输出表单页拉取行数（受 datafactory-service per_page 上限约束）。 */
    private const DATA_FACTORY_PAGE_SIZE = 500;

    /**
     * 图表/指标卡一次性取数的行数上限。
     * 超过时直接报错而不是静默截断，避免用户看到「少算了」的聚合值。
     */
    private const DATA_FACTORY_MAX_ROWS = 50000;

    // jdy2-xj: viewer state（每个请求重新设）
    private \App\Support\Jdy2\DashboardAccess $jdy2Access;

    /** 这次向表单服务取数限定的创建人；null = 不限 */
    private ?array $jdy2Creators = null;

    /** 这次汇总是不是按全部数据算 */
    private bool $jdy2All = false;

    /** 防反推要数条数时，和图表自己的取数一起发；只用一次 */
    private ?\Closure $jdy2Along = null;

    private function jdy2Send(int $companyId, int $systemAppId, string $url, array $payload): \Illuminate\Http\Client\Response
    {
        [$along, $this->jdy2Along] = [$this->jdy2Along, null];

        return ($along === null ? null : $along($url, $payload)) ?? $this->formsClient($companyId, $systemAppId)->post($url, $payload);
    }

    public function query(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $auth = $this->authorizeDashboardView($companyId, $userId, $systemAppId, $columnId);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $published = $this->fetchPublishedDefinition($companyId, $userId, $systemAppId, $columnId);
        if ($published instanceof JsonResponse) {
            return $published;
        }

        $definitionId = isset($published['id']) ? (int) $published['id'] : null;
        $schema = is_array($published['schema'] ?? null) ? $published['schema'] : null;
        if ($definitionId === null || $schema === null) {
            return response()->json([
                'published' => false,
                'definition_id' => null,
                'datasets' => (object) [],
                'widgets' => (object) [],
            ]);
        }

        $plan = $this->buildQueryPlan($schema);
        $datasets = [];
        $widgets = [];

        foreach ($plan['sources'] as $sourceId => $source) {
            try {
                $datasets[$sourceId] = $this->loadSourceDataset(
                    $companyId,
                    $systemAppId,
                    $source['kind'],
                    $source['ref_id'],
                    $source['field_ids'],
                    $source['dataset_name'],
                    (bool) ($source['need_full_rows'] ?? true),
                    $source['filter_field_ids'] ?? []
                );
                $datasets[$sourceId]['fields'] = \App\Support\Jdy2\DashboardAccess::keepFields($datasets[$sourceId]['fields'] ?? [], $source['field_ids']); // jdy2-xj: bound fields only (bulk)
            } catch (\Throwable $e) {
                Log::warning('dashboard.runtime_query.source_failed', [
                    'company_id' => $companyId,
                    'system_app_id' => $systemAppId,
                    'dashboard_column_id' => $columnId,
                    'source_id' => $sourceId,
                    'error' => $e->getMessage(),
                ]);
                $datasets[$sourceId] = [
                    'datasetId' => $sourceId,
                    'datasetName' => $source['dataset_name'],
                    'sourceType' => $source['kind'],
                    'fields' => [],
                    'rows' => [],
                    'error' => $e->getMessage(),
                ];
            }
        }

        foreach ($plan['widgets'] as $widgetId => $meta) {
            $sourceId = $meta['datasetId'] ?? null;
            $entry = [
                'widgetId' => $widgetId,
                'datasetId' => $sourceId,
            ];
            if (! is_string($sourceId) || $sourceId === '') {
                $entry['error'] = '组件未绑定数据源';
            } elseif (! isset($datasets[$sourceId])) {
                $entry['error'] = '数据源不在已发布 Schema 中';
            } elseif (! empty($datasets[$sourceId]['error'])) {
                $entry['error'] = (string) $datasets[$sourceId]['error'];
            }
            $widgets[$widgetId] = $entry;
        }

        return response()->json([
            'published' => true,
            'definition_id' => $definitionId,
            'datasets' => $datasets === [] ? (object) [] : $datasets,
            'widgets' => $widgets === [] ? (object) [] : $widgets,
        ]);
    }

    /**
     * @return JsonResponse|array{is_super_admin: bool}
     */
    private function authorizeDashboardView(
        int $companyId,
        int $userId,
        int $systemAppId,
        int $columnId
    ): JsonResponse|array {
        $path = '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/publish/effective-access';
        $r = $this->companyClient($companyId, $userId)->get($this->companyUrl($path));

        if ($r->status() === 403) {
            return response()->json($r->json() ?: ['message' => '无权访问该应用'], 403);
        }
        if ($r->status() === 404) {
            return response()->json($r->json() ?: ['message' => '未找到'], 404);
        }
        if ($r->failed()) {
            return response()->json([
                'message' => '无法校验仪表盘查看权限',
                'upstream_status' => $r->status(),
            ], 502);
        }

        $data = $r->json();
        if (! is_array($data)) {
            return response()->json(['message' => '仪表盘权限返回异常'], 502);
        }

        $isSuperAdmin = ! empty($data['is_super_admin']);
        if ($isSuperAdmin) {
            return ['is_super_admin' => true];
        }

        if (empty($data['can_read'])) {
            return response()->json(['message' => '无权查看该仪表盘'], 403);
        }

        return ['is_super_admin' => false];
    }

    /**
     * @return JsonResponse|array<string, mixed>
     */
    private function fetchPublishedDefinition(
        int $companyId,
        int $userId,
        int $systemAppId,
        int $columnId
    ): JsonResponse|array {
        $path = '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/dashboard/published';
        $r = $this->companyClient($companyId, $userId)->get($this->companyUrl($path));

        if ($r->status() === 403) {
            return response()->json($r->json() ?: ['message' => '无权查看该仪表盘'], 403);
        }
        if ($r->failed()) {
            return response()->json([
                'message' => '无法读取已发布仪表盘',
                'upstream_status' => $r->status(),
            ], 502);
        }

        $data = $r->json();

        return is_array($data) ? $data : [];
    }

    /**
     * 明细表分页：只读已发布 Schema 中该 table 组件允许的字段，不套关联表单 data_scope。
     *
     * POST .../dashboard/runtime-query/table
     */
    public function queryTable(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $auth = $this->authorizeDashboardView($companyId, $userId, $systemAppId, $columnId);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $data = $this->validateTableQueryRequest($request);

        $published = $this->fetchPublishedDefinition($companyId, $userId, $systemAppId, $columnId);
        if ($published instanceof JsonResponse) {
            return $published;
        }

        $schema = is_array($published['schema'] ?? null) ? $published['schema'] : null;
        if ($schema === null) {
            return response()->json(['message' => '仪表盘尚未发布'], 404);
        }

        return $this->executeTableQuery(
            $companyId,
            $systemAppId,
            $columnId,
            $schema,
            $data,
            null,
            'published'
        );
    }

    /**
     * 草稿明细表分页：校验表单设计器搭建范围，读最新草稿 Schema（或编辑器本地 widget），不套表单 data_scope。
     *
     * POST .../dashboard/runtime-query/draft-table
     */
    public function queryDraftTable(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $auth = $this->authorizeDashboardDesignable($companyId, $userId, $systemAppId);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $data = $this->validateTableQueryRequest($request, true);

        $draft = $this->fetchDraftDefinition($companyId, $userId, $systemAppId, $columnId);
        if ($draft instanceof JsonResponse) {
            return $draft;
        }

        $schema = is_array($draft['schema'] ?? null) ? $draft['schema'] : null;
        $widgetOverride = is_array($data['widget'] ?? null) ? $data['widget'] : null;

        if ($schema === null && $widgetOverride === null) {
            return response()->json(['message' => '仪表盘尚无草稿'], 404);
        }

        return $this->executeTableQuery(
            $companyId,
            $systemAppId,
            $columnId,
            is_array($schema) ? $schema : ['widgets' => []],
            $data,
            $widgetOverride,
            'draft'
        );
    }

    /**
     * 设计态数据集：表单只回字段 schema（图表走 aggregate）；数据工厂仍回物化行。
     *
     * POST .../dashboard/runtime-query/draft-dataset
     * body: { dataset_id: "form:14", field_ids?: string[] }；field_ids 省略时拉全量可选字段（含子表）。
     */
    public function queryDraftDataset(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $auth = $this->authorizeDashboardDesignable($companyId, $userId, $systemAppId);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $data = $request->validate([
            'dataset_id' => 'required|string|max:64',
            'field_ids' => 'sometimes|array',
            'field_ids.*' => 'required|string|max:128',
        ]);

        $datasetId = (string) $data['dataset_id'];
        $ref = $this->parseDatasetRef($datasetId);
        if ($ref === null) {
            return response()->json([
                'message' => 'dataset_id 必须是 form:{columnId} 或 data_factory:{flowId}',
            ], 422);
        }

        $fieldIds = [];
        foreach (is_array($data['field_ids'] ?? null) ? $data['field_ids'] : [] as $id) {
            if (! is_string($id)) {
                continue;
            }
            $trimmed = trim($id);
            if ($trimmed !== '') {
                $fieldIds[] = $trimmed;
            }
        }
        $fieldIds = array_values(array_unique($fieldIds));

        try {
            $dataset = $this->loadSourceDataset(
                $companyId,
                $systemAppId,
                $ref['kind'],
                $ref['id'],
                $fieldIds,
                $this->defaultDatasetName($ref),
                // jdy2-xj: flow rows need full access
                $ref['kind'] === 'data_factory' && $this->jdy2Access->flowIsOpen($this->callDataFactoryFields($companyId, $systemAppId, $ref['id'])['source_forms']),
                []
            );
        } catch (\App\Support\Jdy2\DashboardLimitedException $e) { // jdy2-xj: limited (draft dataset)
            return \App\Support\Jdy2\DashboardAccess::refuse($e);
        } catch (\Throwable $e) {
            Log::warning('dashboard.draft_dataset.failed', [
                'company_id' => $companyId,
                'system_app_id' => $systemAppId,
                'dashboard_column_id' => $columnId,
                'dataset_id' => $datasetId,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json($dataset);
    }

    /**
     * 已发布图表聚合：按组件配置转成通用 aggregate，不回原始实例行。
     *
     * POST .../dashboard/runtime-query/aggregate
     */
    public function queryAggregate(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $auth = $this->authorizeDashboardView($companyId, $userId, $systemAppId, $columnId);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $data = $this->validateAggregateQueryRequest($request);
        $published = $this->fetchPublishedDefinition($companyId, $userId, $systemAppId, $columnId);
        if ($published instanceof JsonResponse) {
            return $published;
        }
        $schema = is_array($published['schema'] ?? null) ? $published['schema'] : null;
        if ($schema === null) {
            return response()->json(['message' => '仪表盘尚未发布'], 404);
        }

        return $this->executeAggregateQuery(
            $companyId,
            $systemAppId,
            $columnId,
            $schema,
            $data,
            null,
            'published'
        );
    }

    /**
     * 草稿图表聚合：校验搭建范围，读草稿 Schema 或编辑器本地 widget。
     *
     * POST .../dashboard/runtime-query/draft-aggregate
     */
    public function queryDraftAggregate(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $auth = $this->authorizeDashboardDesignable($companyId, $userId, $systemAppId);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $data = $this->validateAggregateQueryRequest($request, true);
        $draft = $this->fetchDraftDefinition($companyId, $userId, $systemAppId, $columnId);
        if ($draft instanceof JsonResponse) {
            return $draft;
        }
        $schema = is_array($draft['schema'] ?? null) ? $draft['schema'] : null;
        $widgetOverride = is_array($data['widget'] ?? null) ? $data['widget'] : null;
        if ($schema === null && $widgetOverride === null) {
            return response()->json(['message' => '仪表盘尚无草稿'], 404);
        }

        return $this->executeAggregateQuery(
            $companyId,
            $systemAppId,
            $columnId,
            is_array($schema) ? $schema : ['widgets' => []],
            $data,
            $widgetOverride,
            'draft'
        );
    }

    /**
     * 已发布筛选选项：表单 field-distinct 支持 filters，供级联下拉使用。
     *
     * POST .../dashboard/runtime-query/field-distinct
     */
    public function queryFieldDistinct(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $auth = $this->authorizeDashboardView($companyId, $userId, $systemAppId, $columnId);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $data = $this->validateFieldDistinctRequest($request);
        $published = $this->fetchPublishedDefinition($companyId, $userId, $systemAppId, $columnId);
        if ($published instanceof JsonResponse) {
            return $published;
        }
        $schema = is_array($published['schema'] ?? null) ? $published['schema'] : [];

        return $this->executeFieldDistinctQuery($companyId, $systemAppId, $data, $schema, 'published');
    }

    /**
     * 草稿筛选选项。
     *
     * POST .../dashboard/runtime-query/draft-field-distinct
     */
    public function queryDraftFieldDistinct(Request $request, int $systemAppId, int $columnId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $auth = $this->authorizeDashboardDesignable($companyId, $userId, $systemAppId);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $data = $this->validateFieldDistinctRequest($request);
        $draft = $this->fetchDraftDefinition($companyId, $userId, $systemAppId, $columnId);
        if ($draft instanceof JsonResponse) {
            return $draft;
        }
        $schema = is_array($draft['schema'] ?? null) ? $draft['schema'] : [];

        return $this->executeFieldDistinctQuery($companyId, $systemAppId, $data, $schema, 'draft');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateTableQueryRequest(Request $request, bool $allowWidgetOverride = false): array
    {
        $rules = [
            'widget_id' => 'required|string|max:128',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:200',
            'sort_field' => 'sometimes|nullable|string|max:128',
            'sort_order' => 'sometimes|nullable|string|in:asc,desc',
            'filters' => 'sometimes|array',
            'filters.*.fieldId' => 'required_with:filters|string|max:128',
            'filters.*.operator' => 'required_with:filters|string|max:32',
            'filters.*.value' => 'sometimes|nullable',
            'filters.*.match' => 'sometimes|in:number',
        ];
        if ($allowWidgetOverride) {
            $rules['widget'] = 'sometimes|nullable|array';
        }

        return $request->validate($rules);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateAggregateQueryRequest(Request $request, bool $allowWidgetOverride = false): array
    {
        $rules = [
            'widget_id' => 'required|string|max:128',
            'filters' => 'sometimes|array',
            'filters.*.fieldId' => 'required_with:filters|string|max:128',
            'filters.*.operator' => 'required_with:filters|string|max:32',
            'filters.*.value' => 'sometimes|nullable',
            'filters.*.match' => 'sometimes|in:number',
            'sort' => 'sometimes|nullable|string|max:32',
            'limit' => 'sometimes|integer|min:0|max:2000',
        ];
        if ($allowWidgetOverride) {
            $rules['data_scope'] = 'sometimes|nullable|string|in:viewer,all'; // jdy2-xj: preview scope
            $rules['widget'] = 'sometimes|nullable|array';
        }

        return $request->validate($rules);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateFieldDistinctRequest(Request $request): array
    {
        return $request->validate([
            'dataset_id' => 'required|string|max:64',
            'field_id' => 'required|string|max:128',
            'filters' => 'sometimes|array',
            'filters.*.fieldId' => 'required_with:filters|string|max:128',
            'filters.*.operator' => 'required_with:filters|string|max:32',
            'filters.*.value' => 'sometimes|nullable',
            'filters.*.match' => 'sometimes|in:number',
            'limit_per_field' => 'sometimes|integer|min:1|max:500',
            'page' => 'sometimes|integer|min:1',
            'keyword' => 'sometimes|nullable|string|max:100',
        ]);
    }

    /**
     * 明细表固定窗口查询（非无限分页）。
     * per_page = 显示前 N 条；forms 侧先筛再按 created_at/_id 取最新 N 条，
     * sort_field 仅对窗口内数据排序，合计也只统计这 N 条。
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $widgetOverride
     */
    private function executeTableQuery(
        int $companyId,
        int $systemAppId,
        int $columnId,
        array $schema,
        array $data,
        ?array $widgetOverride,
        string $mode
    ): JsonResponse {
        $page = max(1, (int) ($data['page'] ?? 1));
        $perPage = min(200, max(1, (int) ($data['per_page'] ?? self::PAGE_SIZE)));
        $widgetId = (string) $data['widget_id'];
        $sortField = isset($data['sort_field']) && is_string($data['sort_field'])
            ? trim($data['sort_field'])
            : '';
        $sortOrder = ($data['sort_order'] ?? null) === 'asc' ? 'asc' : 'desc';
        $requestFilters = is_array($data['filters'] ?? null) ? $data['filters'] : [];
        $scopeLabel = $mode === 'draft' ? '草稿' : '已发布';

        $widget = null;
        if ($widgetOverride !== null) {
            $overrideId = isset($widgetOverride['widgetId']) && is_string($widgetOverride['widgetId'])
                ? trim($widgetOverride['widgetId'])
                : '';
            if ($overrideId !== '' && $overrideId !== $widgetId) {
                return response()->json(['message' => 'widget 与 widget_id 不一致'], 422);
            }
            if (($widgetOverride['widgetType'] ?? '') !== 'table') {
                return response()->json(['message' => '明细表组件不存在或不属于'.$scopeLabel.' Schema'], 422);
            }
            $widget = $widgetOverride;
            $widget['widgetId'] = $widgetId;
        } else {
            $widget = $this->findWidgetById($schema, $widgetId);
            if ($widget === null || ($widget['widgetType'] ?? '') !== 'table') {
                return response()->json(['message' => '明细表组件不存在或不属于'.$scopeLabel.' Schema'], 422);
            }
        }

        $sourceId = $this->widgetSourceId($widget);
        $ref = $sourceId !== null ? $this->parseDatasetRef($sourceId) : null;
        if ($ref === null || $sourceId === null) {
            return response()->json(['message' => '明细表未绑定数据源'], 422);
        }
        $formColumnId = $ref['kind'] === 'form' ? $ref['id'] : null;

        $displayFieldIds = $this->collectBoundFieldIds($widget, true);
        $style = is_array($widget['style'] ?? null) ? $widget['style'] : [];
        $styleSort = isset($style['sortField']) && is_string($style['sortField'])
            ? trim($style['sortField'])
            : '';
        if ($styleSort !== '' && ! str_contains($styleSort, '.')) {
            $displayFieldIds[] = $styleSort;
        }
        // jdy2-xj: bound sort only。请求里的排序字段不能自己把自己加进允许范围
        $filterFieldIds = $this->collectFilterFieldIdsForTarget($schema, $widgetId);
        $jdy2Shown = \App\Support\Jdy2\DashboardAccess::shownFieldIds($widget);
        $jdy2Request = array_merge($jdy2Shown, $filterFieldIds);
        $allowFieldIds = array_values(array_unique(array_filter(
            array_merge($displayFieldIds, $filterFieldIds),
            static fn ($id) => is_string($id) && $id !== ''
        )));
        $allowRootFieldIds = array_values(array_filter(
            $allowFieldIds,
            static fn ($id) => ! str_contains($id, '.')
        ));

        foreach ($requestFilters as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            $fieldId = isset($filter['fieldId']) && is_string($filter['fieldId'])
                ? trim($filter['fieldId'])
                : '';
            // jdy2-xj: bound filters only
            if ($fieldId === '' || ! in_array($fieldId, $jdy2Request, true)) {
                return response()->json(['message' => '筛选字段不在'.$scopeLabel.'明细表允许范围内'], 422);
            }
        }
        if ($sortField !== '') {
            if (str_contains($sortField, '.') || ($sortField !== $styleSort && ! in_array($sortField, $jdy2Shown, true))) {
                return response()->json(['message' => '排序字段不在'.$scopeLabel.'明细表允许范围内'], 422);
            }
        }

        // 页面筛选始终为 AND，组件过滤单独成组，避免「任一」绕过页面筛选。
        $effectiveFilters = $this->mergeComponentQueryFilters([], $requestFilters, $allowFieldIds);
        try {
            $filterGroup = [
                'match_mode' => ($widget['dataBinding']['filterMatchMode'] ?? '') === 'any' ? 'any' : 'all',
                'filters' => $this->mergeComponentQueryFilters($widget, [], $allowFieldIds, true),
            ];
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // 展示排序：请求参数优先于组件配置；子表叶子列（含点号）不参与服务端排序
        $effectiveSort = $sortField !== '' ? $sortField : $styleSort;
        if ($effectiveSort !== '' && str_contains($effectiveSort, '.')) {
            $effectiveSort = '';
        }

        if ($ref['kind'] === 'data_factory') {
            return $this->executeDataFactoryTableQuery(
                $companyId,
                $systemAppId,
                $columnId,
                $ref['id'],
                $sourceId,
                $widgetId,
                $widget,
                $perPage,
                $effectiveSort,
                $sortOrder,
                $effectiveFilters,
                $mode,
                $filterGroup
            );
        }

        // jdy2-xj: table viewer scope
        try {
            $jdy2Form = $this->jdy2Access->form($systemAppId, (int) $formColumnId);
            if (! $jdy2Form['can_read']) {
                throw \App\Support\Jdy2\DashboardAccess::formDenied();
            }
            $this->jdy2Creators = $jdy2Form['creators'];
        } catch (\App\Support\Jdy2\DashboardLimitedException $e) {
            return \App\Support\Jdy2\DashboardAccess::refuse($e);
        }

        try {
            $meta = $this->fetchDisplayFields($companyId, $systemAppId, (int) $formColumnId);
            $definitionId = isset($meta['definition_id']) ? (int) $meta['definition_id'] : 0;
            if ($definitionId <= 0) {
                throw new \RuntimeException('该表单还没有定义，无法查询数据');
            }

            $resolved = $this->resolveTableFieldBindings($meta, $allowFieldIds);
            $rootFieldIds = $resolved['root_field_ids'];
            $subformSpecs = $resolved['subform_specs'];
            $fields = $resolved['fields'];
            $fieldTypeById = [];
            foreach ($fields as $field) {
                $fieldTypeById[$field['fieldId']] = $field['fieldType'];
            }
            foreach ($resolved['subform_meta'] as $subform) {
                foreach ($subform['children'] as $child) {
                    $fieldTypeById[$subform['fieldId'].'.'.$child['fieldId']] = $child['fieldType'];
                }
            }

            $columns = $this->buildTableColumns($widget, $fields, $resolved['subform_meta']);
            // jdy2-xj: shown columns only。看不到的字段不给；筛选、排序用的字段只用来查，不跟着行出来
            $jdy2Hidden = $this->jdy2Access->hiddenFields($systemAppId, $definitionId);
            foreach ([...array_column($requestFilters, 'fieldId'), $effectiveSort] as $jdy2Field) {
                if (isset($jdy2Hidden[$jdy2Field])) {
                    throw new \App\Support\Jdy2\DashboardLimitedException('你没有查看这个字段的权限，不能按它筛选或排序', 403, 'DASHBOARD_SOURCE_DENIED');
                }
            }
            $columns = \App\Support\Jdy2\DashboardAccess::visibleColumns($columns, $jdy2Hidden);
            $rootFieldIds = array_values(array_intersect($rootFieldIds, array_column($columns, 'fieldId')));
            if ($columns === []) {
                return response()->json(['widget_id' => $widgetId, 'dataset_id' => $sourceId, 'columns' => [], 'items' => [], 'page' => 1,
                    'per_page' => $perPage, 'has_more' => false, 'total' => 0, 'summary' => (object) []]);
            }
            $summaryFieldIds = [];
            foreach ($columns as $column) {
                if (($column['fieldType'] ?? '') === 'subform') {
                    $containerId = $column['fieldId'] ?? '';
                    if (! is_string($containerId) || $containerId === '') {
                        continue;
                    }
                    $children = is_array($column['children'] ?? null) ? $column['children'] : [];
                    foreach ($children as $child) {
                        if (! is_array($child)) {
                            continue;
                        }
                        $childId = $child['fieldId'] ?? '';
                        if (! is_string($childId) || $childId === '' || str_contains($childId, '.')) {
                            continue;
                        }
                        // 子表叶子：containerCode.childCode，供查询侧从 lines 汇总
                        $summaryFieldIds[] = $containerId.'.'.$childId;
                    }

                    continue;
                }
                $fieldId = $column['fieldId'] ?? '';
                // 与指标卡一致：不按类型过滤；能否转成数字由查询侧识别。
                if (! is_string($fieldId) || $fieldId === '' || str_contains($fieldId, '.')) {
                    continue;
                }
                $summaryFieldIds[] = $fieldId;
            }

            $pageResult = $this->callDashboardTableQuery(
                $companyId,
                $systemAppId,
                $definitionId,
                $rootFieldIds,
                $summaryFieldIds,
                $page,
                $perPage,
                $effectiveSort,
                $sortOrder,
                $effectiveFilters,
                $fieldTypeById,
                $subformSpecs,
                $filterGroup
            );

            return response()->json([
                'widget_id' => $widgetId,
                'dataset_id' => $sourceId,
                'columns' => $columns,
                'items' => \App\Support\Jdy2\DashboardAccess::project($pageResult['items'], $columns),
                'page' => $pageResult['page'],
                'per_page' => $pageResult['per_page'],
                'has_more' => $pageResult['has_more'],
                'total' => $pageResult['total'],
                'summary' => $pageResult['summary'],
            ]);
        } catch (\App\Support\Jdy2\DashboardLimitedException $e) { // jdy2-xj: limited (table)
            return \App\Support\Jdy2\DashboardAccess::refuse($e);
        } catch (\Throwable $e) {
            Log::warning('dashboard.runtime_query.table_failed', [
                'company_id' => $companyId,
                'system_app_id' => $systemAppId,
                'dashboard_column_id' => $columnId,
                'widget_id' => $widgetId,
                'mode' => $mode,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    /**
     * 把图表/指标卡/排行榜/进度图转成 forms 通用 aggregate 请求。
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>|null  $widgetOverride
     */
    private function executeAggregateQuery(
        int $companyId,
        int $systemAppId,
        int $columnId,
        array $schema,
        array $data,
        ?array $widgetOverride,
        string $mode
    ): JsonResponse {
        $widgetId = (string) $data['widget_id'];
        $requestFilters = is_array($data['filters'] ?? null) ? $data['filters'] : [];
        $scopeLabel = $mode === 'draft' ? '草稿' : '已发布';
        $chartTypes = ['bar', 'line', 'pie', 'metric', 'ranking', 'progress'];

        $widget = null;
        if ($widgetOverride !== null) {
            $overrideId = isset($widgetOverride['widgetId']) && is_string($widgetOverride['widgetId'])
                ? trim($widgetOverride['widgetId'])
                : '';
            if ($overrideId !== '' && $overrideId !== $widgetId) {
                return response()->json(['message' => 'widget 与 widget_id 不一致'], 422);
            }
            $widgetType = isset($widgetOverride['widgetType']) && is_string($widgetOverride['widgetType'])
                ? $widgetOverride['widgetType']
                : '';
            if (! in_array($widgetType, $chartTypes, true)) {
                return response()->json(['message' => '组件不是可聚合图表'], 422);
            }
            $widget = $widgetOverride;
            $widget['widgetId'] = $widgetId;
        } else {
            $widget = $this->findWidgetById($schema, $widgetId);
            $widgetType = is_array($widget) && isset($widget['widgetType']) && is_string($widget['widgetType'])
                ? $widget['widgetType']
                : '';
            if ($widget === null || ! in_array($widgetType, $chartTypes, true)) {
                return response()->json(['message' => '组件不存在或不属于'.$scopeLabel.' Schema'], 422);
            }
        }
        $widget = $this->normalizeWidgetComparisonModes($widget);

        $sourceId = $this->widgetSourceId($widget);
        $ref = $sourceId !== null ? $this->parseDatasetRef($sourceId) : null;
        if ($ref === null || $sourceId === null) {
            return response()->json(['message' => '组件未绑定数据源'], 422);
        }

        $displayFieldIds = $this->collectBoundFieldIds($widget, true);
        $filterFieldIds = $this->collectFilterFieldIdsForTarget($schema, $widgetId);
        $allowFieldIds = array_values(array_unique(array_filter(
            array_merge($displayFieldIds, $filterFieldIds),
            static fn ($id) => is_string($id) && $id !== ''
        )));

        foreach ($requestFilters as $filter) {
            if (! is_array($filter)) {
                continue;
            }
            $fieldId = isset($filter['fieldId']) && is_string($filter['fieldId'])
                ? trim($filter['fieldId'])
                : '';
            // jdy2-xj: bound filters only (aggregate)
            if ($fieldId === '' || ! in_array($fieldId, array_merge(\App\Support\Jdy2\DashboardAccess::shownFieldIds($widget), $filterFieldIds), true)) {
                return response()->json(['message' => '筛选字段不在'.$scopeLabel.'组件允许范围内'], 422);
            }
        }

        // 页面筛选始终为 AND。组件过滤单独成组，避免「任一」绕过页面筛选或数据范围。
        $effectiveFilters = $this->mergeComponentQueryFilters([], $requestFilters, $allowFieldIds);
        try {
            $filterGroup = [
                'match_mode' => ($widget['dataBinding']['filterMatchMode'] ?? '') === 'any' ? 'any' : 'all',
                'filters' => $this->mergeComponentQueryFilters($widget, [], $allowFieldIds, true),
            ];
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $dimensions = $this->collectAggregateDimensions($widget);
        $metrics = $this->collectAggregateMetrics($widget);
        if ($metrics === []) {
            return response()->json(['message' => '组件未绑定指标'], 422);
        }

        $style = is_array($widget['style'] ?? null) ? $widget['style'] : [];
        $sort = isset($data['sort']) && is_string($data['sort']) && trim($data['sort']) !== ''
            ? trim($data['sort'])
            : $this->defaultAggregateSort($widgetType, $style);
        $limit = array_key_exists('limit', $data)
            ? (int) $data['limit']
            : $this->defaultAggregateLimit($widgetType, $style);

        try {
            // jdy2-xj: aggregate scope
            $this->jdy2All = $this->jdy2Access->summaryScope($schema, $mode, $data['data_scope'] ?? null, $systemAppId) === \App\Support\Jdy2\DashboardAccess::ALL;
            $jdy2Limited = false;
            if ($ref['kind'] === 'form') {
                $jdy2Form = $this->jdy2Access->form($systemAppId, $ref['id']);
                if (! $this->jdy2All && ! $jdy2Form['can_read']) {
                    throw \App\Support\Jdy2\DashboardAccess::formDenied();
                }
                $this->jdy2Creators = $this->jdy2All ? null : $jdy2Form['creators'];
                // 没有这张表全部数据权限、也不能搭建这个应用的人：只看总合计，不能筛选（RT4-7）
                $jdy2Limited = $this->jdy2All && (! $jdy2Form['can_read'] || $jdy2Form['creators'] !== null) && ! $this->jdy2Access->unrestricted($systemAppId);
                if ($jdy2Limited && $effectiveFilters !== []) {
                    throw \App\Support\Jdy2\DashboardAccess::noFilter();
                }
            }
            if ($ref['kind'] === 'data_factory') {
                return $this->executeDataFactoryWidgetAggregate(
                    $companyId,
                    $systemAppId,
                    $sourceId,
                    $ref['id'],
                    $widgetId,
                    $widget,
                    $dimensions,
                    $metrics,
                    $effectiveFilters,
                    $allowFieldIds,
                    $sort,
                    $limit,
                    $filterGroup
                );
            }

            $meta = $this->fetchDisplayFields($companyId, $systemAppId, $ref['id']);
            $definitionId = isset($meta['definition_id']) ? (int) $meta['definition_id'] : 0;
            if ($definitionId <= 0) {
                throw new \RuntimeException('该表单还没有定义，无法查询数据');
            }

            $resolved = $this->resolveTableFieldBindings($meta, $allowFieldIds);
            $fieldTypeById = [];
            foreach ($resolved['fields'] as $field) {
                $fieldTypeById[$field['fieldId']] = $field['fieldType'];
            }
            foreach ($resolved['subform_meta'] as $subform) {
                foreach ($subform['children'] as $child) {
                    $fieldTypeById[$subform['fieldId'].'.'.$child['fieldId']] = $child['fieldType'];
                }
            }

            $comparison = $this->collectAggregateComparison($widget, $dimensions, $fieldTypeById);
            // jdy2-xj: inference guard (form)
            $jdy2Check = null;
            // 不能按自己看不到的字段（设计器里设成隐藏的）筛选，不管统计范围（RT4-4）
            $jdy2Hidden = $effectiveFilters === [] ? [] : $this->jdy2Access->hiddenFields($systemAppId, $definitionId);
            foreach ($effectiveFilters as $jdy2F) {
                if (isset($jdy2Hidden[(string) ($jdy2F['fieldId'] ?? '')])) {
                    throw new \App\Support\Jdy2\DashboardLimitedException('不能按你看不到的字段筛选', 403, 'DASHBOARD_SOURCE_DENIED');
                }
            }
            if ($jdy2Limited) {
                // 「按全部数据」时只给不带条件的总合计：不分组、不做同比环比；隐藏字段做的指标不给（RT4-7）
                \App\Support\Jdy2\DashboardAccess::assertTotalOnly($metrics, $filterGroup, false, $this->jdy2Access->hiddenFields($systemAppId, $definitionId));
                $dimensions = [];
                $comparison = \App\Support\Jdy2\DashboardAccess::NO_COMPARISON;
                // 门槛按他看不到的记录来自多少个提交人算，不少于 5 个才给；和取数同一套条件、每次现数不缓存（RT4-9、RT4-10）
                $jdy2People = $this->jdy2Submitters($companyId, $systemAppId, $definitionId, $fieldTypeById, $resolved['subform_specs'], $filterGroup,
                    array_values(array_unique(array_map('strval', array_column($metrics, 'fieldId')))), $jdy2Form['can_read'] ? ($jdy2Form['creators'] ?? []) : []);
                \App\Support\Jdy2\DashboardAccess::assertEnoughPeople($jdy2People);   // 不够就不去取合计
                $jdy2Check = fn (array $r): array => \App\Support\Jdy2\DashboardAccess::totalOnly($r, $jdy2People);
            }
            $sort = $this->applyComparisonSort($widget, $sort, $comparison);
            $result = $this->callDashboardAggregate(
                $companyId,
                $systemAppId,
                $definitionId,
                $effectiveFilters,
                $fieldTypeById,
                $resolved['subform_specs'],
                $dimensions,
                $metrics,
                $sort,
                $limit,
                $comparison,
                $filterGroup
            );

            $result = $jdy2Check === null ? $result : $jdy2Check($result); // jdy2-xj: total only (form)

            return response()->json($this->wrapAggregateResponse($widgetId, $sourceId, $result) + array_intersect_key($result, ['notice' => 1]));
        } catch (\App\Support\Jdy2\DashboardLimitedException $e) { // jdy2-xj: limited (aggregate)
            return \App\Support\Jdy2\DashboardAccess::refuse($e);
        } catch (\Throwable $e) {
            if ($e instanceof \RuntimeException && $e->getMessage() === 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED') {
                return response()->json([
                    'code' => 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED',
                    'message' => '聚合分类过多，请缩小筛选范围或设置 TopN',
                ], 422);
            }
            Log::warning('dashboard.runtime_query.aggregate_failed', [
                'company_id' => $companyId,
                'system_app_id' => $systemAppId,
                'dashboard_column_id' => $columnId,
                'widget_id' => $widgetId,
                'mode' => $mode,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    /**
     * 筛选下拉：按数据源调用 forms / datafactory 的 field-distinct（可带上级 filters）。
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $schema
     */
    private function executeFieldDistinctQuery(
        int $companyId,
        int $systemAppId,
        array $data,
        array $schema,
        string $mode
    ): JsonResponse {
        $datasetId = (string) $data['dataset_id'];
        $fieldId = trim((string) $data['field_id']);
        $ref = $this->parseDatasetRef($datasetId);
        if ($ref === null) {
            return response()->json(['message' => 'dataset_id 必须是 form:{columnId} 或 data_factory:{flowId}'], 422);
        }
        $requestFilters = is_array($data['filters'] ?? null) ? $data['filters'] : [];
        $limit = min(500, max(1, (int) ($data['limit_per_field'] ?? 200)));
        $page = max(1, (int) ($data['page'] ?? 1));
        $keyword = isset($data['keyword']) && is_string($data['keyword']) ? trim($data['keyword']) : '';
        $publishedFields = [];

        if ($mode === 'published') {
            $allowedDatasets = $this->schemaDatasetIds($schema);
            if (! in_array($datasetId, $allowedDatasets, true)) {
                return response()->json(['message' => '数据源不在已发布仪表盘中'], 422);
            }
            $publishedFields = $this->schemaDatasetFieldIds($schema, $datasetId);
            if (! in_array($fieldId, $publishedFields, true)) {
                return response()->json(['message' => '字段不在已发布仪表盘允许范围内'], 422);
            }
            foreach ($requestFilters as $filter) {
                if (! is_array($filter)) {
                    continue;
                }
                $fid = isset($filter['fieldId']) && is_string($filter['fieldId'])
                    ? trim($filter['fieldId'])
                    : '';
                if ($fid !== '' && ! in_array($fid, $publishedFields, true)) {
                    return response()->json(['message' => '筛选字段不在已发布仪表盘允许范围内'], 422);
                }
            }
        }

        try {
            if ($ref['kind'] === 'data_factory') {
                $schemaFields = $this->callDataFactoryFields($companyId, $systemAppId, $ref['id']);
                // jdy2-xj: flow options access
                if (! $this->jdy2Access->flowIsOpen($schemaFields['source_forms'])) {
                    return response()->json(['rows' => [], 'dataset_id' => $datasetId, 'page' => $page, 'per_page' => $limit, 'has_more' => false]);
                }
                $fields = $this->buildDataFactoryFields($schemaFields['fields']);
                $allowed = array_map(static fn (array $f) => $f['fieldId'], $fields);
                if (! in_array($fieldId, $allowed, true)) {
                    return response()->json(['message' => '字段不在数据流输出表中'], 422);
                }
                if ($mode === 'published') {
                    foreach ($requestFilters as $filter) {
                        if (! is_array($filter)) {
                            continue;
                        }
                        $fid = isset($filter['fieldId']) && is_string($filter['fieldId'])
                            ? trim($filter['fieldId'])
                            : '';
                        if ($fid !== '' && ! in_array($fid, $allowed, true)) {
                            return response()->json(['message' => '筛选字段不在数据流输出表中'], 422);
                        }
                    }
                }
                $dfFilters = $this->toDataFactoryFilters($requestFilters, $mode === 'published' ? $publishedFields : $allowed);
                $distinct = $this->callDataFactoryFieldDistinct(
                    $companyId,
                    $systemAppId,
                    $ref['id'],
                    [$fieldId],
                    $dfFilters,
                    $limit,
                    $page,
                    $keyword
                );

                return response()->json([
                    'rows' => $distinct['rows'],
                    'dataset_id' => $datasetId,
                    'page' => $distinct['page'],
                    'per_page' => $distinct['per_page'],
                    'has_more' => $distinct['has_more'],
                ]);
            }

            // jdy2-xj: options viewer scope
            $jdy2Form = $this->jdy2Access->form($systemAppId, $ref['id']);
            if (! $jdy2Form['can_read']) {
                return response()->json(['rows' => [], 'dataset_id' => $datasetId, 'page' => $page, 'per_page' => $limit, 'has_more' => false]);
            }
            $this->jdy2Creators = $jdy2Form['creators'];
            $wantedFieldIds = [$fieldId];
            foreach ($requestFilters as $filter) {
                if (! is_array($filter)) {
                    continue;
                }
                $fid = isset($filter['fieldId']) && is_string($filter['fieldId'])
                    ? trim($filter['fieldId'])
                    : '';
                if ($fid !== '') {
                    $wantedFieldIds[] = $fid;
                }
            }
            $meta = $this->fetchDisplayFields($companyId, $systemAppId, $ref['id']);
            $definitionId = isset($meta['definition_id']) ? (int) $meta['definition_id'] : 0;
            if ($definitionId <= 0) {
                throw new \RuntimeException('该表单还没有定义，无法查询数据');
            }
            // jdy2-xj: hidden options
            if (array_intersect_key(array_flip($wantedFieldIds), $this->jdy2Access->hiddenFields($systemAppId, $definitionId)) !== []) {
                return response()->json(['rows' => [], 'dataset_id' => $datasetId, 'page' => $page, 'per_page' => $limit, 'has_more' => false]);
            }
            $resolved = $this->resolveTableFieldBindings($meta, array_values(array_unique($wantedFieldIds)));
            $allowed = $resolved['root_field_ids'];
            foreach ($resolved['subform_meta'] as $subform) {
                foreach ($subform['children'] as $child) {
                    $allowed[] = $subform['fieldId'].'.'.$child['fieldId'];
                }
            }
            $allowed = array_values(array_unique($allowed));
            if (! in_array($fieldId, $allowed, true)) {
                return response()->json(['message' => '字段不在表单可选范围内'], 422);
            }
            $fieldTypeById = [];
            foreach ($resolved['fields'] as $field) {
                $fieldTypeById[$field['fieldId']] = $field['fieldType'];
            }
            foreach ($resolved['subform_meta'] as $subform) {
                foreach ($subform['children'] as $child) {
                    $fieldTypeById[$subform['fieldId'].'.'.$child['fieldId']] = $child['fieldType'];
                }
            }
            $safeFilters = [];
            foreach ($requestFilters as $filter) {
                if (! is_array($filter)) {
                    continue;
                }
                $fid = isset($filter['fieldId']) && is_string($filter['fieldId'])
                    ? trim($filter['fieldId'])
                    : '';
                if ($fid === '' || ! in_array($fid, $allowed, true)) {
                    if ($mode === 'published' && $fid !== '') {
                        return response()->json(['message' => '筛选字段不在已发布仪表盘允许范围内'], 422);
                    }
                    continue;
                }
                $safeFilters[] = $filter;
            }
            $distinct = $this->callDashboardFieldDistinct(
                $companyId,
                $systemAppId,
                $definitionId,
                [$fieldId],
                $resolved['subform_specs'],
                $safeFilters,
                $fieldTypeById,
                $limit,
                $page,
                $keyword
            );

            return response()->json([
                'rows' => $distinct['rows'],
                'dataset_id' => $datasetId,
                'page' => $distinct['page'],
                'per_page' => $distinct['per_page'],
                'has_more' => $distinct['has_more'],
            ]);
        } catch (\App\Support\Jdy2\DashboardLimitedException $e) { // jdy2-xj: limited (options)
            return \App\Support\Jdy2\DashboardAccess::refuse($e);
        } catch (\Throwable $e) {
            Log::warning('dashboard.runtime_query.field_distinct_failed', [
                'company_id' => $companyId,
                'system_app_id' => $systemAppId,
                'dataset_id' => $datasetId,
                'mode' => $mode,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    /**
     * @param  array<string, mixed>  $widget
     * @return list<array{fieldId: string, dateGranularity: string, dateFormat: string}>
     */
    private function collectAggregateDimensions(array $widget): array
    {
        $binding = is_array($widget['dataBinding'] ?? null) ? $widget['dataBinding'] : [];
        $out = [];
        foreach (is_array($binding['dimensions'] ?? null) ? $binding['dimensions'] : [] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $fieldId = isset($item['fieldId']) && is_string($item['fieldId']) ? trim($item['fieldId']) : '';
            if ($fieldId === '') {
                continue;
            }
            $out[] = [
                'fieldId' => $fieldId,
                'dateGranularity' => isset($item['dateGranularity']) && is_string($item['dateGranularity'])
                    ? $item['dateGranularity']
                    : 'year_month',
                'dateFormat' => isset($item['dateFormat']) && is_string($item['dateFormat'])
                    ? $item['dateFormat']
                    : '',
            ];
            if (count($out) >= 2) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $widget
     * @return list<array{fieldId: string, aggregation: string, name: string}>
     */
    private function collectAggregateMetrics(array $widget): array
    {
        $binding = is_array($widget['dataBinding'] ?? null) ? $widget['dataBinding'] : [];
        $widgetType = isset($widget['widgetType']) && is_string($widget['widgetType'])
            ? $widget['widgetType']
            : '';
        $raw = [];
        if ($widgetType === 'progress') {
            $current = is_array($binding['currentValueField'] ?? null) ? $binding['currentValueField'] : [];
            $target = is_array($binding['targetValueField'] ?? null) ? $binding['targetValueField'] : [];
            $raw = array_merge($current, $target);
            if ($raw === []) {
                $raw = is_array($binding['metrics'] ?? null) ? $binding['metrics'] : [];
            }
        } else {
            $raw = is_array($binding['metrics'] ?? null) ? $binding['metrics'] : [];
            if ($widgetType === 'pie') {
                $raw = array_slice($raw, 0, 1);
            }
        }
        $out = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $fieldId = isset($item['fieldId']) && is_string($item['fieldId']) ? trim($item['fieldId']) : '';
            if ($fieldId === '') {
                continue;
            }
            $name = '';
            if (isset($item['alias']) && is_string($item['alias']) && trim($item['alias']) !== '') {
                $name = trim($item['alias']);
            } elseif (isset($item['fieldName']) && is_string($item['fieldName'])) {
                $name = trim($item['fieldName']);
            }
            $aggregation = isset($item['aggregation']) && is_string($item['aggregation'])
                ? trim($item['aggregation'])
                : 'sum';
            $out[] = [
                'fieldId' => $fieldId,
                'aggregation' => $aggregation,
                'name' => $name !== '' ? $name : $fieldId,
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $widget
     * @param  list<array{fieldId: string, dateGranularity: string, dateFormat: string}>  $dimensions
     * @param  array<string, string>  $fieldTypeById
     * @return array{mode: string, time_field: string, granularity: string, display: string}
     */
    private function collectAggregateComparison(array $widget, array $dimensions, array $fieldTypeById): array
    {
        $widgetType = isset($widget['widgetType']) && is_string($widget['widgetType'])
            ? $widget['widgetType']
            : '';
        $style = is_array($widget['style'] ?? null) ? $widget['style'] : [];
        $none = [
            'mode' => 'none',
            'time_field' => '',
            'granularity' => 'year_month',
            'display' => 'series',
        ];
        if ($widgetType === 'pie') {
            return $none;
        }
        if ($widgetType === 'progress' && ($style['progressDisplay'] ?? '') !== 'growth') {
            return $none;
        }

        $mode = 'none';
        $binding = is_array($widget['dataBinding'] ?? null) ? $widget['dataBinding'] : [];
        $currentMetrics = is_array($binding['currentValueField'] ?? null) ? $binding['currentValueField'] : [];
        $targetMetrics = is_array($binding['targetValueField'] ?? null) ? $binding['targetValueField'] : [];
        if ($widgetType === 'progress' && ($currentMetrics !== [] || $targetMetrics !== [])) {
            $metricLists = [$currentMetrics, $targetMetrics];
        } else {
            $metricLists = [is_array($binding['metrics'] ?? null) ? $binding['metrics'] : []];
        }
        foreach ($metricLists as $list) {
            foreach ($list as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $calc = '';
                foreach (['calculation', 'advancedCalculation'] as $key) {
                    if (isset($item[$key]) && is_string($item[$key]) && trim($item[$key]) !== '') {
                        $calc = trim($item[$key]);
                        break;
                    }
                }
                if ($calc === 'yoy_mom') {
                    continue;
                }
                if ($calc === 'mom' || $calc === 'yoy') {
                    $mode = $calc;
                    break 2;
                }
            }
        }
        if ($mode === 'none') {
            return $none;
        }

        $timeField = '';
        $granularity = 'year_month';
        $hasNonDate = false;
        foreach ($dimensions as $dimension) {
            $type = $fieldTypeById[$dimension['fieldId']] ?? '';
            if ($this->isDashboardDateFieldType($type)) {
                if ($timeField === '') {
                    $timeField = $dimension['fieldId'];
                    $granularity = $dimension['dateGranularity'] !== ''
                        ? $dimension['dateGranularity']
                        : 'year_month';
                }
            } else {
                $hasNonDate = true;
            }
        }
        if ($timeField === '') {
            return $none;
        }
        $display = 'series';
        if (in_array($widgetType, ['metric', 'progress'], true) || ($widgetType === 'ranking' && $hasNonDate)) {
            $display = 'latest';
        }

        return [
            'mode' => $mode,
            'time_field' => $timeField,
            'granularity' => $granularity,
            'display' => $display,
        ];
    }

    private function isDashboardDateFieldType(string $fieldType): bool
    {
        return in_array($fieldType, ['date', 'datetime', 'dateRange', 'date_range', 'date_time', 'time'], true);
    }

    /**
     * @param  array<string, mixed>  $widget
     * @param  array{mode: string, time_field: string, granularity: string, display: string}  $comparison
     */
    private function applyComparisonSort(array $widget, string $sort, array $comparison): string
    {
        $mode = $comparison['mode'] ?? 'none';
        if ($mode !== 'mom' && $mode !== 'yoy') {
            return $sort;
        }
        $widgetType = isset($widget['widgetType']) && is_string($widget['widgetType'])
            ? $widget['widgetType']
            : '';
        if ($widgetType === 'bar' || $widgetType === 'line') {
            return 'period_asc';
        }
        if ($widgetType !== 'ranking') {
            return $sort;
        }
        $style = is_array($widget['style'] ?? null) ? $widget['style'] : [];
        if (($style['rankingSortBy'] ?? '') === 'change') {
            return ($style['sortOrder'] ?? null) === 'asc' ? 'change_asc' : 'change_desc';
        }

        return ($style['sortOrder'] ?? null) === 'asc' ? 'metric_asc' : 'metric_desc';
    }

    /**
     * 同一组件混用 mom/yoy 时保留第一个，其余改为 none。不按冲突项的对比期计算。
     *
     * @param  array<string, mixed>  $widget
     * @return array<string, mixed>
     */
    private function normalizeWidgetComparisonModes(array $widget): array
    {
        $binding = is_array($widget['dataBinding'] ?? null) ? $widget['dataBinding'] : [];
        $widgetType = isset($widget['widgetType']) && is_string($widget['widgetType'])
            ? $widget['widgetType']
            : '';
        $current = is_array($binding['currentValueField'] ?? null) ? $binding['currentValueField'] : [];
        $target = is_array($binding['targetValueField'] ?? null) ? $binding['targetValueField'] : [];
        $keys = ($widgetType === 'progress' && ($current !== [] || $target !== []))
            ? ['currentValueField', 'targetValueField']
            : ['metrics'];
        $mode = null;
        foreach ($keys as $key) {
            $list = is_array($binding[$key] ?? null) ? $binding[$key] : [];
            foreach ($list as $index => $item) {
                if (! is_array($item)) {
                    continue;
                }
                $calc = $this->readMetricCalculation($item);
                if ($calc !== 'mom' && $calc !== 'yoy') {
                    if (($item['calculation'] ?? null) === 'yoy_mom' || ($item['advancedCalculation'] ?? null) === 'yoy_mom') {
                        $list[$index]['calculation'] = 'none';
                        $list[$index]['advancedCalculation'] = 'none';
                    }
                    continue;
                }
                if ($mode === null || $calc === $mode) {
                    $mode = $mode ?? $calc;
                    $list[$index]['calculation'] = $calc;
                    $list[$index]['advancedCalculation'] = $calc;
                    continue;
                }
                $list[$index]['calculation'] = 'none';
                $list[$index]['advancedCalculation'] = 'none';
            }
            $binding[$key] = $list;
        }
        $widget['dataBinding'] = $binding;

        return $widget;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function readMetricCalculation(array $item): string
    {
        foreach (['calculation', 'advancedCalculation'] as $key) {
            if (! isset($item[$key]) || ! is_string($item[$key])) {
                continue;
            }
            $calc = trim($item[$key]);
            if ($calc === 'yoy_mom') {
                return 'none';
            }
            if ($calc === '') {
                continue;
            }
            if (in_array($calc, ['none', 'ratio', 'mom', 'yoy'], true)) {
                return $calc;
            }
        }

        return 'none';
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function wrapAggregateResponse(string $widgetId, string $sourceId, array $result): array
    {
        $payload = [
            'widget_id' => $widgetId,
            'dataset_id' => $sourceId,
            'categories' => $result['categories'] ?? [],
            'periods' => $result['periods'] ?? [],
            'series' => $result['series'] ?? [],
            'totals' => $result['totals'] ?? [],
            'comparison' => $result['comparison'] ?? ['mode' => 'none'],
        ];
        if (array_key_exists('last_update_time', $result)) {
            $payload['last_update_time'] = $result['last_update_time'];
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $style
     */
    private function defaultAggregateSort(string $widgetType, array $style): string
    {
        if ($widgetType === 'ranking') {
            return ($style['sortOrder'] ?? null) === 'asc' ? 'metric_asc' : 'metric_desc';
        }
        $sort = isset($style['sort']) && is_string($style['sort']) ? trim($style['sort']) : '';
        if ($sort === '' || $sort === 'default') {
            return 'metric_desc';
        }

        return $sort;
    }

    /**
     * @param  array<string, mixed>  $style
     */
    private function defaultAggregateLimit(string $widgetType, array $style): int
    {
        if (in_array($widgetType, ['pie', 'metric'], true)) {
            return 0;
        }
        if (empty($style['limitEnabled'])) {
            return 0;
        }
        if ($widgetType === 'ranking') {
            $n = (int) ($style['topN'] ?? 10);

            return $n > 0 ? $n : 10;
        }
        if ($widgetType === 'progress') {
            $n = (int) ($style['limit'] ?? 8);

            return $n > 0 ? $n : 8;
        }
        $n = (int) ($style['limit'] ?? $style['topN'] ?? ($widgetType === 'line' ? 8 : 6));

        return $n > 0 ? $n : 0;
    }

    /**
     * 数据工厂明细表：latest_n / filters / sort 全部下推到 datafactory-service，
     * 返回的就是窗口内的 N 条，合计只统计这 N 条。
     *
     * @param  array<string, mixed>  $widget
     * @param  list<array<string, mixed>>  $filters
     */
    private function executeDataFactoryTableQuery(
        int $companyId,
        int $systemAppId,
        int $columnId,
        int $flowId,
        string $sourceId,
        string $widgetId,
        array $widget,
        int $perPage,
        string $sortField,
        string $sortOrder,
        array $filters,
        string $mode,
        array $filterGroup
    ): JsonResponse {
        try {
            // jdy2-xj: flow table access
            if (! $this->jdy2Access->flowIsOpen($this->callDataFactoryFields($companyId, $systemAppId, $flowId)['source_forms'])) {
                throw \App\Support\Jdy2\DashboardAccess::flowDenied();
            }
            $schema = $this->callDataFactoryFields($companyId, $systemAppId, $flowId);
            $fields = $this->buildDataFactoryFields($schema['fields']);
            $allowedCodes = array_map(static fn (array $f) => $f['fieldId'], $fields);
            foreach ($filterGroup['filters'] as $filter) {
                if (! in_array($filter['fieldId'], $allowedCodes, true)) {
                    return response()->json(['message' => '过滤字段不在数据流输出字段范围内'], 422);
                }
            }

            $columns = $this->buildTableColumns($widget, $fields);
            $fieldCodes = [];
            foreach ($columns as $column) {
                $fieldId = $column['fieldId'] ?? '';
                if (is_string($fieldId) && in_array($fieldId, $allowedCodes, true)) {
                    $fieldCodes[] = $fieldId;
                }
            }
            // jdy2-xj: flow columns only。空列表在数据工厂那边等于「全部字段」
            if ($fieldCodes === []) {
                return response()->json(['widget_id' => $widgetId, 'dataset_id' => $sourceId, 'columns' => [], 'items' => [], 'page' => 1,
                    'per_page' => $perPage, 'has_more' => false, 'total' => 0, 'summary' => (object) []]);
            }
            $fieldCodes = array_values(array_unique($fieldCodes));

            if ($sortField !== '' && ! in_array($sortField, $allowedCodes, true)) {
                $sortField = '';
            }

            $result = $this->callDataFactoryRows($companyId, $systemAppId, $flowId, [
                'field_codes' => $fieldCodes,
                'filters' => $this->toDataFactoryFilters($filters, $allowedCodes),
                'filter_group' => [
                    'match_mode' => $filterGroup['match_mode'],
                    'filters' => $this->toDataFactoryFilters($filterGroup['filters'], $allowedCodes),
                ],
                'sort_field' => $sortField !== '' ? $sortField : null,
                'sort_order' => $sortOrder,
                'latest_n' => $perPage,
            ]);

            return response()->json([
                'widget_id' => $widgetId,
                'dataset_id' => $sourceId,
                'columns' => $columns,
                'items' => \App\Support\Jdy2\DashboardAccess::project($result['items'], $columns),
                'page' => 1,
                'per_page' => $perPage,
                'has_more' => false,
                'total' => count($result['items']),
                'summary' => $this->buildTableSummary($result['items'], $columns),
                'last_update_time' => $result['last_update_time'] ?? $schema['last_update_time'],
            ]);
        } catch (\App\Support\Jdy2\DashboardLimitedException $e) { // jdy2-xj: limited (flow table)
            return \App\Support\Jdy2\DashboardAccess::refuse($e);
        } catch (\Throwable $e) {
            Log::warning('dashboard.runtime_query.data_factory_table_failed', [
                'company_id' => $companyId,
                'system_app_id' => $systemAppId,
                'dashboard_column_id' => $columnId,
                'flow_id' => $flowId,
                'widget_id' => $widgetId,
                'mode' => $mode,
                'error' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 502);
        }
    }

    /**
     * 仪表盘筛选条件（fieldId）→ 数据工厂筛选条件（field_code），字段不在白名单内直接丢弃。
     *
     * @param  list<array<string, mixed>>  $filters
     * @param  list<string>  $allowedCodes
     * @return list<array{field_code: string, operator: string, value: mixed}>
     */
    private function toDataFactoryFilters(array $filters, array $allowedCodes): array
    {
        $out = [];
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
            if ($fieldId === '' || $operator === '' || ! in_array($fieldId, $allowedCodes, true)) {
                continue;
            }
            $next = [
                'field_code' => $fieldId,
                'operator' => $operator,
                'value' => $filter['value'] ?? null,
            ];
            if (($filter['match'] ?? '') === 'number') {
                $next['match'] = 'number';
            }
            $out[] = $next;
        }

        return $out;
    }

    /**
     * 编辑器数据源下拉：可接入仪表盘的数据流列表。
     * 只校验仪表盘搭建权限，不要求用户具备数据工厂操作权限；不返回物理表名。
     *
     * GET /api/v1/system-apps/{systemAppId}/dashboard/data-factory/flows
     */
    public function dataFactoryFlows(Request $request, int $systemAppId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $auth = $this->authorizeDashboardDesignable($companyId, $userId, $systemAppId);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $keyword = trim((string) $request->query('keyword', ''));

        try {
            $items = $this->callDataFactoryFlows($companyId, $systemAppId, $keyword);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        $out = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $flowId = (int) ($item['flow_id'] ?? 0);
            if ($flowId <= 0) {
                continue;
            }
            $name = trim((string) ($item['dataset_name'] ?? ''));
            if ($name === '') {
                $name = trim((string) ($item['flow_name'] ?? ''));
            }
            $out[] = [
                // 物理表名不下发到前端
                'datasetId' => self::DATA_FACTORY_PREFIX.$flowId,
                'flowId' => $flowId,
                'flowName' => trim((string) ($item['flow_name'] ?? '')),
                'datasetName' => $name !== '' ? $name : ('数据流 '.$flowId),
                'lastUpdateTime' => is_string($item['last_update_time'] ?? null) ? $item['last_update_time'] : null,
                'status' => is_string($item['status'] ?? null) ? $item['status'] : 'ready',
                'fieldCount' => (int) ($item['field_count'] ?? 0),
            ];
        }

        return response()->json(['items' => $out]);
    }

    /**
     * 编辑器字段面板：数据流输出表字段（field_code 为唯一 key，field_name 仅展示）。
     *
     * GET /api/v1/system-apps/{systemAppId}/dashboard/data-factory/flows/{flowId}/fields
     */
    public function dataFactoryFields(Request $request, int $systemAppId, int $flowId): JsonResponse
    {
        if (($ctx = $this->ensureContext($request)) !== null) {
            return $ctx;
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);

        $auth = $this->authorizeDashboardDesignable($companyId, $userId, $systemAppId);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        try {
            $schema = $this->callDataFactoryFields($companyId, $systemAppId, $flowId);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 502);
        }

        return response()->json([
            'datasetId' => self::DATA_FACTORY_PREFIX.$flowId,
            'datasetName' => $schema['dataset_name'] !== '' ? $schema['dataset_name'] : $schema['flow_name'],
            'lastUpdateTime' => $schema['last_update_time'],
            'fields' => $this->buildDataFactoryFields($schema['fields']),
        ]);
    }

    private function authorizeDashboardDesignable(
        int $companyId,
        int $userId,
        int $systemAppId
    ): JsonResponse|true {
        $r = $this->companyClient($companyId, $userId)->get(
            $this->companyUrl('/api/v1/system-apps/designable')
        );

        if ($r->status() === 403) {
            return response()->json($r->json() ?: ['message' => '无权访问该应用'], 403);
        }
        if ($r->failed()) {
            return response()->json([
                'message' => '无法校验表单设计器权限',
                'upstream_status' => $r->status(),
            ], 502);
        }

        $payload = $r->json();
        $items = [];
        if (is_array($payload)) {
            if (isset($payload['items']) && is_array($payload['items'])) {
                $items = $payload['items'];
            } elseif (array_is_list($payload)) {
                $items = $payload;
            }
        }

        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $id = (int) ($item['id'] ?? $item['system_app_id'] ?? $item['system_id'] ?? 0);
            if ($id === $systemAppId) {
                return true;
            }
        }

        return response()->json(['message' => '该应用不在表单设计器可用范围内'], 403);
    }

    /**
     * @return JsonResponse|array<string, mixed>
     */
    private function fetchDraftDefinition(
        int $companyId,
        int $userId,
        int $systemAppId,
        int $columnId
    ): JsonResponse|array {
        $path = '/api/v1/system-apps/'.$systemAppId.'/columns/'.$columnId.'/dashboard/definition';
        $r = $this->companyClient($companyId, $userId)->get($this->companyUrl($path));

        if ($r->status() === 403) {
            return response()->json($r->json() ?: ['message' => '该应用不在表单设计器可用范围内'], 403);
        }
        if ($r->status() === 404) {
            return [];
        }
        if ($r->failed()) {
            return response()->json([
                'message' => '无法读取仪表盘草稿',
                'upstream_status' => $r->status(),
            ], 502);
        }

        $data = $r->json();

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array{
     *   sources: array<string, array{
     *     kind: string,
     *     ref_id: int,
     *     field_ids: list<string>,
     *     filter_field_ids: list<string>,
     *     dataset_name: string,
     *     need_full_rows: bool
     *   }>,
     *   widgets: array<string, array{datasetId: string|null}>
     * }
     */
    private function buildQueryPlan(array $schema): array
    {
        $sources = [];
        $widgets = [];
        $widgetSourceById = [];
        $rawWidgets = is_array($schema['widgets'] ?? null) ? $schema['widgets'] : [];

        foreach ($rawWidgets as $widget) {
            if (! is_array($widget)) {
                continue;
            }
            $widgetId = isset($widget['widgetId']) && is_string($widget['widgetId'])
                ? $widget['widgetId']
                : '';
            if ($widgetId === '') {
                continue;
            }

            $sourceId = $this->widgetSourceId($widget);
            $ref = $sourceId !== null ? $this->parseDatasetRef($sourceId) : null;
            $widgets[$widgetId] = ['datasetId' => $ref !== null ? $sourceId : null];
            $widgetSourceById[$widgetId] = $ref !== null ? $sourceId : null;
            if ($ref === null || $sourceId === null) {
                continue;
            }

            $fieldIds = $this->collectBoundFieldIds($widget, true);
            $style = is_array($widget['style'] ?? null) ? $widget['style'] : [];
            $sortField = isset($style['sortField']) && is_string($style['sortField'])
                ? trim($style['sortField'])
                : '';
            if ($sortField !== '') {
                $fieldIds[] = $sortField;
            }

            $sourceName = '';
            $dataSource = is_array($widget['dataSource'] ?? null) ? $widget['dataSource'] : [];
            if (isset($dataSource['sourceName']) && is_string($dataSource['sourceName'])) {
                $sourceName = trim($dataSource['sourceName']);
            }

            // 表单与数据工厂图表都走 aggregate，不再把原始行拉到浏览器。
            if (! isset($sources[$sourceId])) {
                $sources[$sourceId] = [
                    'kind' => $ref['kind'],
                    'ref_id' => $ref['id'],
                    'field_ids' => $fieldIds,
                    'filter_field_ids' => [],
                    'dataset_name' => $sourceName !== '' ? $sourceName : $this->defaultDatasetName($ref),
                    'need_full_rows' => false,
                ];
            } else {
                $sources[$sourceId]['field_ids'] = array_values(array_unique(array_merge(
                    $sources[$sourceId]['field_ids'],
                    $fieldIds
                )));
                if ($sources[$sourceId]['dataset_name'] === '' && $sourceName !== '') {
                    $sources[$sourceId]['dataset_name'] = $sourceName;
                }
            }
        }

        // 筛选组件无 dataSource：把筛选字段并入其关联目标组件的数据源 field_ids
        foreach ($rawWidgets as $widget) {
            if (! is_array($widget) || ($widget['widgetType'] ?? '') !== 'filter') {
                continue;
            }
            $filterFieldId = $this->readFilterWidgetFieldId($widget);
            if ($filterFieldId === null) {
                continue;
            }
            $style = is_array($widget['style'] ?? null) ? $widget['style'] : [];
            $targets = is_array($style['targetWidgetIds'] ?? null) ? $style['targetWidgetIds'] : [];
            foreach ($targets as $targetId) {
                if (! is_string($targetId) || $targetId === '') {
                    continue;
                }
                $sourceId = $widgetSourceById[$targetId] ?? null;
                if (! is_string($sourceId) || $sourceId === '' || ! isset($sources[$sourceId])) {
                    continue;
                }
                $sources[$sourceId]['field_ids'] = array_values(array_unique(array_merge(
                    $sources[$sourceId]['field_ids'],
                    [$filterFieldId]
                )));
                $sources[$sourceId]['filter_field_ids'] = array_values(array_unique(array_merge(
                    $sources[$sourceId]['filter_field_ids'],
                    [$filterFieldId]
                )));
            }
        }

        return ['sources' => $sources, 'widgets' => $widgets];
    }

    /**
     * 已发布 Schema 里出现过的数据源 ID（form:{columnId} / data_factory:{flowId}）。
     *
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function schemaDatasetIds(array $schema): array
    {
        $ids = [];
        $rawWidgets = is_array($schema['widgets'] ?? null) ? $schema['widgets'] : [];
        foreach ($rawWidgets as $widget) {
            if (! is_array($widget)) {
                continue;
            }
            $sourceId = $this->widgetSourceId($widget);
            if ($sourceId !== null) {
                $ids[] = $sourceId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * 已发布仪表盘里，某个数据源允许被 field-distinct 使用的字段。
     * 只含绑定维度/指标/组件筛选、筛选组件映射字段和已绑定的子表字段。
     *
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function schemaDatasetFieldIds(array $schema, string $datasetId): array
    {
        $ids = [];
        $widgetSourceById = [];
        $rawWidgets = is_array($schema['widgets'] ?? null) ? $schema['widgets'] : [];
        foreach ($rawWidgets as $widget) {
            if (! is_array($widget)) {
                continue;
            }
            $widgetId = isset($widget['widgetId']) && is_string($widget['widgetId'])
                ? $widget['widgetId']
                : '';
            $sourceId = $this->widgetSourceId($widget);
            if ($widgetId !== '') {
                $widgetSourceById[$widgetId] = $sourceId;
            }
            if ($sourceId !== $datasetId) {
                continue;
            }
            $ids = array_merge($ids, \App\Support\Jdy2\DashboardAccess::shownFieldIds($widget)); // jdy2-xj: shown fields only (options)
        }
        foreach ($rawWidgets as $widget) {
            if (! is_array($widget) || ($widget['widgetType'] ?? '') !== 'filter') {
                continue;
            }
            $filterFieldId = $this->readFilterWidgetFieldId($widget);
            if ($filterFieldId === null) {
                continue;
            }
            $style = is_array($widget['style'] ?? null) ? $widget['style'] : [];
            $targets = is_array($style['targetWidgetIds'] ?? null) ? $style['targetWidgetIds'] : [];
            foreach ($targets as $targetId) {
                if (! is_string($targetId) || $targetId === '') {
                    continue;
                }
                if (($widgetSourceById[$targetId] ?? null) !== $datasetId) {
                    continue;
                }
                $ids[] = $filterFieldId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $widget
     */
    private function widgetSourceId(array $widget): ?string
    {
        $dataSource = is_array($widget['dataSource'] ?? null) ? $widget['dataSource'] : [];
        if (isset($dataSource['sourceId']) && is_string($dataSource['sourceId'])) {
            $sourceId = trim($dataSource['sourceId']);

            return $sourceId !== '' ? $sourceId : null;
        }
        if (isset($widget['datasetId']) && is_string($widget['datasetId'])) {
            $sourceId = trim($widget['datasetId']);

            return $sourceId !== '' ? $sourceId : null;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $widget
     */
    private function readFilterWidgetFieldId(array $widget): ?string
    {
        $binding = is_array($widget['dataBinding'] ?? null) ? $widget['dataBinding'] : [];
        foreach (['filters', 'dimensions'] as $key) {
            $list = is_array($binding[$key] ?? null) ? $binding[$key] : [];
            $first = $list[0] ?? null;
            if (! is_array($first)) {
                continue;
            }
            $fieldId = isset($first['fieldId']) && is_string($first['fieldId'])
                ? trim($first['fieldId'])
                : '';
            if ($fieldId !== '') {
                return $fieldId;
            }
        }

        return null;
    }

    /**
     * 合并组件自身过滤与页面筛选（含主表和子表字段）。
     * $normalizeValues 只表示是否做算子校验、多值拆分和最近 N 天换算，不表示组件类型。
     * 页面筛选保持原值形态，组件自身过滤才开启规范化。
     *
     * @param  array<string, mixed>  $widget
     * @param  list<array<string, mixed>>  $requestFilters
     * @param  list<string>  $allowFieldIds
     * @return list<array{fieldId: string, operator: string, value: mixed}>
     */
    private function mergeComponentQueryFilters(
        array $widget,
        array $requestFilters,
        array $allowFieldIds,
        bool $normalizeValues = false
    ): array {
        $binding = is_array($widget['dataBinding'] ?? null) ? $widget['dataBinding'] : [];
        $rawBindingFilters = is_array($binding['filters'] ?? null) ? $binding['filters'] : [];
        $out = [];
        $append = function (array $filter) use (&$out, $allowFieldIds, $normalizeValues): void {
            $prepared = $this->prepareComponentFilter($filter, $allowFieldIds, $normalizeValues);
            if ($prepared !== null) {
                $out[] = $prepared;
            }
        };

        foreach ($rawBindingFilters as $filter) {
            if (is_array($filter)) {
                $append($filter);
            }
        }
        foreach ($requestFilters as $filter) {
            if (is_array($filter)) {
                $append($filter);
            }
        }

        return $out;
    }

    /**
     * 字段必须在白名单内。空字段、空算子和未填值的条件不参与过滤。
     *
     * @param  array<string, mixed>  $filter
     * @param  list<string>  $allowFieldIds
     * @return array{fieldId: string, operator: string, value: mixed}|null
     */
    private function prepareComponentFilter(array $filter, array $allowFieldIds, bool $normalizeValues): ?array
    {
        $fieldId = isset($filter['fieldId']) && is_string($filter['fieldId'])
            ? trim($filter['fieldId'])
            : '';
        $operator = isset($filter['operator']) && is_string($filter['operator'])
            ? trim($filter['operator'])
            : '';
        if ($fieldId === '' || $operator === '' || ! in_array($fieldId, $allowFieldIds, true)) {
            return null;
        }
        if ($operator === 'not_empty') {
            $operator = 'is_not_empty';
        }
        $value = $filter['value'] ?? null;
        if ($normalizeValues) {
            [$operator, $value] = $this->normalizeComponentFilterValue($operator, $value);
        }
        if (! $this->componentFilterHasValue($operator, $value)) {
            return null;
        }

        $prepared = [
            'fieldId' => $fieldId,
            'operator' => $operator,
            'value' => $value,
        ];
        if (($filter['match'] ?? '') === 'number') {
            $prepared['match'] = 'number';
        }

        return $prepared;
    }

    /**
     * 校验组件过滤算子，拆分中英文逗号，并保留 0、false 和单边范围的端点。
     *
     * @return array{0: string, 1: mixed}
     */
    private function normalizeComponentFilterValue(string $operator, mixed $value): array
    {
        $supported = ['eq', 'neq', 'in', 'not_in', 'contains', 'not_contains', 'gt', 'gte', 'lt', 'lte', 'between', 'today', 'yesterday', 'this_week', 'this_month', 'this_quarter', 'this_year', 'recent_days', 'is_empty', 'is_not_empty'];
        if (! in_array($operator, $supported, true)) {
            throw new \InvalidArgumentException('不支持的组件过滤条件');
        }
        $values = is_array($value)
            ? $value
            : (in_array($operator, ['in', 'not_in'], true) && is_string($value) ? preg_split('/[,，]/u', $value) : [$value]);
        if (! is_array($values) || ! array_is_list($values)) {
            throw new \InvalidArgumentException('过滤条件值格式无效');
        }
        $value = array_map(static function ($item) {
            if ($item !== null && ! is_scalar($item)) {
                throw new \InvalidArgumentException('过滤条件值格式无效');
            }

            return is_bool($item) ? ($item ? 'true' : 'false') : (is_string($item) ? trim($item) : $item);
        }, $values);
        if (in_array($operator, ['in', 'not_in'], true)) {
            $value = array_values(array_filter($value, static fn ($item) => $item !== null && $item !== ''));
        }
        if ($operator === 'recent_days' && $value !== [] && $value[0] !== null && $value[0] !== '') {
            $value = $this->recentDaysToShanghaiRange($value);
            $operator = 'between';
        }

        return [$operator, $value];
    }

    /**
     * 最近 N 天转为包含今天在内的上海自然日范围。
     *
     * @param  list<mixed>  $value
     * @return list<string>
     */
    private function recentDaysToShanghaiRange(array $value): array
    {
        if (count($value) !== 1 || filter_var($value[0], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new \InvalidArgumentException('最近天数必须为正整数');
        }
        $today = new \DateTimeImmutable('today', new \DateTimeZone('Asia/Shanghai'));

        return [
            $today->sub(new \DateInterval('P'.((int) $value[0] - 1).'D'))->format('Y-m-d'),
            $today->format('Y-m-d'),
        ];
    }

    private function componentFilterHasValue(string $operator, mixed $value): bool
    {
        if (in_array($operator, ['is_empty', 'is_not_empty', 'today', 'yesterday', 'this_week', 'this_month', 'this_quarter', 'this_year'], true)) {
            return true;
        }
        $values = is_array($value) ? $value : [$value];
        foreach ($values as $item) {
            if ($item === null || $item === [] || (is_string($item) && trim($item) === '') || $item === '') {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private function collectFilterFieldIdsForTarget(array $schema, string $targetWidgetId): array
    {
        $ids = [];
        $rawWidgets = is_array($schema['widgets'] ?? null) ? $schema['widgets'] : [];
        foreach ($rawWidgets as $widget) {
            if (! is_array($widget) || ($widget['widgetType'] ?? '') !== 'filter') {
                continue;
            }
            $style = is_array($widget['style'] ?? null) ? $widget['style'] : [];
            $targets = is_array($style['targetWidgetIds'] ?? null) ? $style['targetWidgetIds'] : [];
            if (! in_array($targetWidgetId, $targets, true)) {
                continue;
            }
            $fieldId = $this->readFilterWidgetFieldId($widget);
            if ($fieldId !== null) {
                $ids[] = $fieldId;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>|null
     */
    private function findWidgetById(array $schema, string $widgetId): ?array
    {
        $rawWidgets = is_array($schema['widgets'] ?? null) ? $schema['widgets'] : [];
        foreach ($rawWidgets as $widget) {
            if (! is_array($widget)) {
                continue;
            }
            if (($widget['widgetId'] ?? null) === $widgetId) {
                return $widget;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $widget
     * @return list<string>
     */
    private function collectBoundFieldIds(array $widget, bool $includeSubform = false): array
    {
        $binding = is_array($widget['dataBinding'] ?? null) ? $widget['dataBinding'] : [];
        $ids = [];
        foreach (['dimensions', 'metrics', 'filters', 'currentValueField', 'targetValueField'] as $key) {
            $list = is_array($binding[$key] ?? null) ? $binding[$key] : [];
            foreach ($list as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $fieldId = isset($item['fieldId']) && is_string($item['fieldId'])
                    ? trim($item['fieldId'])
                    : '';
                if ($fieldId === '') {
                    continue;
                }
                if (! $includeSubform && str_contains($fieldId, '.')) {
                    continue;
                }
                $ids[] = $fieldId;
            }
        }

        return array_values(array_unique($ids));
    }

    private function parseFormColumnId(string $datasetId): ?int
    {
        if (! str_starts_with($datasetId, 'form:')) {
            return null;
        }
        $n = (int) substr($datasetId, 5);

        return $n > 0 ? $n : null;
    }

    private function parseDataFactoryFlowId(string $datasetId): ?int
    {
        if (! str_starts_with($datasetId, self::DATA_FACTORY_PREFIX)) {
            return null;
        }
        $n = (int) substr($datasetId, strlen(self::DATA_FACTORY_PREFIX));

        return $n > 0 ? $n : null;
    }

    /**
     * 数据源 ID：form:{columnId}（表单）或 data_factory:{flowId}（数据工厂输出表）。
     *
     * @return array{kind: string, id: int}|null
     */
    private function parseDatasetRef(string $datasetId): ?array
    {
        $formColumnId = $this->parseFormColumnId($datasetId);
        if ($formColumnId !== null) {
            return ['kind' => 'form', 'id' => $formColumnId];
        }
        $flowId = $this->parseDataFactoryFlowId($datasetId);
        if ($flowId !== null) {
            return ['kind' => 'data_factory', 'id' => $flowId];
        }

        return null;
    }

    /**
     * @param  array{kind: string, id: int}  $ref
     */
    private function defaultDatasetName(array $ref): string
    {
        return $ref['kind'] === 'data_factory'
            ? ('数据流 '.$ref['id'])
            : ('表单 '.$ref['id']);
    }

    /**
     * @param  list<string>  $fieldIds
     * @param  list<string>  $filterFieldIds
     * @return array<string, mixed>
     */
    private function loadSourceDataset(
        int $companyId,
        int $systemAppId,
        string $kind,
        int $refId,
        array $fieldIds,
        string $datasetName,
        bool $needFullRows = true,
        array $filterFieldIds = []
    ): array {
        if ($kind === 'data_factory') {
            return $this->loadDataFactoryDataset(
                $companyId,
                $systemAppId,
                $refId,
                $fieldIds,
                $datasetName,
                $needFullRows,
                $filterFieldIds
            );
        }

        return $this->loadFormDataset(
            $companyId,
            $systemAppId,
            $refId,
            $fieldIds,
            $datasetName,
            $needFullRows,
            $filterFieldIds
        );
    }

    /**
     * @param  list<string>  $fieldIds
     * @param  list<string>  $filterFieldIds
     * @return array<string, mixed>
     */
    private function loadFormDataset(
        int $companyId,
        int $systemAppId,
        int $formColumnId,
        array $fieldIds,
        string $datasetName,
        bool $needFullRows = true,
        array $filterFieldIds = []
    ): array {
        $meta = $this->fetchDisplayFields($companyId, $systemAppId, $formColumnId);
        $definitionId = isset($meta['definition_id']) ? (int) $meta['definition_id'] : 0;
        if ($definitionId <= 0) {
            throw new \RuntimeException('该表单还没有定义，无法查询数据');
        }

        $title = '';
        if (isset($meta['form_title']) && is_string($meta['form_title'])) {
            $title = trim($meta['form_title']);
        }
        if ($title !== '') {
            $datasetName = $title;
        }

        $resolved = $this->resolveTableFieldBindings($meta, $fieldIds);
        $fields = $this->buildDatasetFieldsFromResolved($resolved);
        $rootKeys = $resolved['root_field_ids'];
        $subformSpecs = $resolved['subform_specs'];

        // 仅明细表使用的数据源：不全量回传展示行，只保留筛选字段供下拉选项；明细行走分页接口。
        if (! $needFullRows) {
            $allowedChoiceIds = $rootKeys;
            foreach ($resolved['subform_meta'] as $subform) {
                foreach ($subform['children'] as $child) {
                    $allowedChoiceIds[] = $subform['fieldId'].'.'.$child['fieldId'];
                }
            }
            $allowedChoiceIds = array_values(array_unique($allowedChoiceIds));
            $choiceKeys = array_values(array_unique(array_filter(
                $filterFieldIds,
                static fn ($id) => is_string($id) && $id !== '' && in_array($id, $allowedChoiceIds, true)
            )));
            $choiceRows = []; // jdy2-xj: no bulk choices (form)

            return [
                'datasetId' => 'form:'.$formColumnId,
                'datasetName' => $datasetName,
                'sourceType' => 'form',
                'fields' => $fields,
                'rows' => $choiceRows,
                'total' => 0,
                'table_paged' => true,
            ];
        }

        $rows = $subformSpecs !== []
            ? $this->fetchAllDatasetRowsWithSubforms(
                $companyId,
                $systemAppId,
                $definitionId,
                $rootKeys,
                $subformSpecs
            )
            : $this->fetchAllInstanceRows($companyId, $systemAppId, $definitionId, $rootKeys);

        return [
            'datasetId' => 'form:'.$formColumnId,
            'datasetName' => $datasetName,
            'sourceType' => 'form',
            'fields' => $fields,
            'rows' => $rows,
            'total' => count($rows),
            'table_paged' => false,
        ];
    }

    /**
     * 数据工厂输出表数据源：只读最近一次物化结果，字段 key 为 field_code。
     *
     * @param  list<string>  $fieldIds
     * @param  list<string>  $filterFieldIds
     * @return array<string, mixed>
     */
    private function loadDataFactoryDataset(
        int $companyId,
        int $systemAppId,
        int $flowId,
        array $fieldIds,
        string $datasetName,
        bool $needFullRows,
        array $filterFieldIds
    ): array {
        $schema = $this->callDataFactoryFields($companyId, $systemAppId, $flowId);
        $fields = $this->buildDataFactoryFields($schema['fields']);
        $allowedCodes = array_map(static fn (array $f) => $f['fieldId'], $fields);

        $name = trim((string) ($schema['dataset_name'] ?? ''));
        if ($name === '') {
            $name = trim((string) ($schema['flow_name'] ?? ''));
        }
        if ($name !== '') {
            $datasetName = $name;
        }

        $base = [
            'datasetId' => self::DATA_FACTORY_PREFIX.$flowId,
            'datasetName' => $datasetName,
            'sourceType' => 'data_factory',
            'fields' => $fields,
            'last_update_time' => $schema['last_update_time'] ?? null,
        ];

        // 仅明细表使用的数据源：明细行走 latest_n 接口，这里只回筛选下拉选项。
        if (! $needFullRows) {
            $choiceCodes = array_values(array_unique(array_filter(
                $filterFieldIds,
                static fn ($id) => is_string($id) && in_array($id, $allowedCodes, true)
            )));
            $choiceRows = []; // jdy2-xj: no bulk choices (flow)

            return $base + [
                'rows' => $choiceRows,
                'total' => 0,
                'table_paged' => true,
            ];
        }

        $requested = array_values(array_unique(array_filter(
            $fieldIds,
            static fn ($id) => is_string($id) && in_array($id, $allowedCodes, true)
        )));
        $rows = $this->fetchAllDataFactoryRows(
            $companyId,
            $systemAppId,
            $flowId,
            $requested !== [] ? $requested : $allowedCodes
        );

        return $base + [
            'rows' => $rows,
            'total' => count($rows),
            'table_paged' => false,
        ];
    }

    /**
     * @param  list<array{field_code: string, field_name: string, field_type: string}>  $schemaFields
     * @return list<array{fieldId: string, fieldName: string, fieldType: string}>
     */
    private function buildDataFactoryFields(array $schemaFields): array
    {
        $out = [];
        foreach ($schemaFields as $field) {
            if (! is_array($field)) {
                continue;
            }
            $code = isset($field['field_code']) && is_string($field['field_code'])
                ? trim($field['field_code'])
                : '';
            if ($code === '') {
                continue;
            }
            $label = isset($field['field_name']) && is_string($field['field_name'])
                ? trim($field['field_name'])
                : '';
            $out[] = [
                // fieldId 一律是 field_code：仪表盘保存/查询的唯一 key
                'fieldId' => $code,
                'fieldName' => $label !== '' ? $label : $code,
                'fieldType' => $this->mapDataFactoryFieldType(
                    isset($field['field_type']) && is_string($field['field_type']) ? $field['field_type'] : ''
                ),
            ];
        }

        return $out;
    }

    /**
     * datafactory 标准字段类型 → 仪表盘组件/筛选类型。
     */
    private function mapDataFactoryFieldType(string $type): string
    {
        return match (strtolower(trim($type))) {
            'integer', 'number' => 'number',
            'date', 'datetime', 'time' => 'date',
            'boolean' => 'select',
            default => 'text',
        };
    }

    /**
     * 图表/指标卡数据集：服务端已筛选，按页取齐；超过上限直接报错，不静默截断。
     *
     * @param  list<string>  $fieldCodes
     * @return list<array<string, mixed>>
     */
    private function fetchAllDataFactoryRows(
        int $companyId,
        int $systemAppId,
        int $flowId,
        array $fieldCodes
    ): array {
        $rows = [];
        $page = 1;

        while ($page <= self::MAX_PAGES) {
            $result = $this->callDataFactoryRows($companyId, $systemAppId, $flowId, [
                'field_codes' => $fieldCodes,
                'page' => $page,
                'per_page' => self::DATA_FACTORY_PAGE_SIZE,
            ]);

            if ($page === 1 && $result['total'] > self::DATA_FACTORY_MAX_ROWS) {
                throw new \RuntimeException(sprintf(
                    '数据流输出表共 %d 行，超过仪表盘单次取数上限 %d 行，请在数据流中先做汇总或缩小范围',
                    $result['total'],
                    self::DATA_FACTORY_MAX_ROWS
                ));
            }

            foreach ($result['items'] as $item) {
                if (is_array($item)) {
                    $rows[] = $item;
                }
            }

            if ($result['items'] === [] || ! $result['has_more']) {
                break;
            }
            $page++;
        }

        return $rows;
    }

    /**
     * @param  array{
     *   root_field_ids: list<string>,
     *   fields: list<array{fieldId: string, fieldName: string, fieldType: string}>,
     *   subform_specs: list<array<string, mixed>>,
     *   subform_meta: array<string, array{fieldId: string, fieldName: string, children: list<array{fieldId: string, fieldName: string, fieldType: string}>}>
     * }  $resolved
     * @return list<array{fieldId: string, fieldName: string, fieldType: string, children?: list<array{fieldId: string, fieldName: string, fieldType: string}>}>
     */
    private function buildDatasetFieldsFromResolved(array $resolved): array
    {
        $fields = $resolved['fields'];
        foreach ($resolved['subform_meta'] as $subform) {
            $children = [];
            foreach ($subform['children'] as $child) {
                $children[] = [
                    'fieldId' => $subform['fieldId'].'.'.$child['fieldId'],
                    'fieldName' => $child['fieldName'],
                    'fieldType' => $child['fieldType'],
                ];
            }
            $fields[] = [
                'fieldId' => $subform['fieldId'],
                'fieldName' => $subform['fieldName'],
                'fieldType' => 'subform',
                'children' => $children,
            ];
        }

        return $fields;
    }

    /**
     * 分页拉取明细查询并把 `__subforms` 展成 `row[容器]=[行]`，供图表 expandRows 使用。
     *
     * @param  list<string>  $rootFieldIds
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @return list<array<string, mixed>>
     */
    private function fetchAllDatasetRowsWithSubforms(
        int $companyId,
        int $systemAppId,
        int $definitionId,
        array $rootFieldIds,
        array $subformSpecs
    ): array {
        $rows = [];
        $page = 1;
        $hasMore = true;

        while ($hasMore && $page <= self::MAX_PAGES) {
            $result = $this->callDashboardTableQuery(
                $companyId,
                $systemAppId,
                $definitionId,
                $rootFieldIds,
                [],
                $page,
                self::PAGE_SIZE,
                '',
                'desc',
                [],
                [],
                $subformSpecs
            );

            foreach ($result['items'] as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $rows[] = $this->nestSubformsIntoRow($item);
            }

            $hasMore = ! empty($result['has_more']);
            $page++;
            if ($result['items'] === []) {
                break;
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function nestSubformsIntoRow(array $item): array
    {
        $subforms = is_array($item['__subforms'] ?? null) ? $item['__subforms'] : [];
        unset($item['__subforms']);
        foreach ($subforms as $code => $lines) {
            if (! is_string($code) || $code === '' || ! is_array($lines)) {
                continue;
            }
            $item[$code] = array_values($lines);
        }

        return $item;
    }

    /**
     * @param  array<string, mixed>  $widget
     * @param  list<array{fieldId: string, fieldName: string, fieldType: string}>  $fields
     * @param  array<string, array{fieldId: string, fieldName: string, children: list<array{fieldId: string, fieldName: string, fieldType: string, dateFormat?: string|null, numberFormat?: string|null}>}>  $subformMeta
     * @return list<array{fieldId: string, fieldName: string, fieldType: string, dateFormat?: string|null, numberFormat?: string|null, children?: list<array{fieldId: string, fieldName: string, fieldType: string, dateFormat?: string|null, numberFormat?: string|null}>}>
     */
    private function buildTableColumns(array $widget, array $fields, array $subformMeta = []): array
    {
        $metaById = [];
        foreach ($fields as $field) {
            $metaById[$field['fieldId']] = $field;
        }
        $binding = is_array($widget['dataBinding'] ?? null) ? $widget['dataBinding'] : [];
        $columns = [];
        $emittedSubforms = [];
        $pendingChildren = [];

        $flushSubform = function (string $containerCode) use (&$columns, &$pendingChildren, &$emittedSubforms, $subformMeta): void {
            if ($containerCode === '' || isset($emittedSubforms[$containerCode])) {
                $pendingChildren = [];

                return;
            }
            $children = $pendingChildren[$containerCode] ?? [];
            $pendingChildren = [];
            if ($children === []) {
                return;
            }
            $meta = $subformMeta[$containerCode] ?? null;
            $columns[] = [
                'fieldId' => $containerCode,
                'fieldName' => is_array($meta) ? (string) ($meta['fieldName'] ?? $containerCode) : $containerCode,
                'fieldType' => 'subform',
                'dateFormat' => null,
                'numberFormat' => null,
                'children' => array_values($children),
            ];
            $emittedSubforms[$containerCode] = true;
        };

        foreach ($this->orderedTableBindingFields($widget) as $item) {
            $key = ($item['__binding_key'] ?? '') === 'metrics' ? 'metrics' : 'dimensions';
            unset($item['__binding_key']);
            if (! is_array($item)) {
                continue;
            }
            $fieldId = isset($item['fieldId']) && is_string($item['fieldId'])
                ? trim($item['fieldId'])
                : '';
            if ($fieldId === '') {
                continue;
            }

            if (str_contains($fieldId, '.')) {
                [$containerCode, $childCode] = array_pad(explode('.', $fieldId, 2), 2, '');
                $containerCode = trim($containerCode);
                $childCode = trim($childCode);
                if ($containerCode === '' || $childCode === '' || ! isset($subformMeta[$containerCode])) {
                    continue;
                }
                foreach (array_keys($pendingChildren) as $pendingCode) {
                    if ($pendingCode !== $containerCode) {
                        $flushSubform($pendingCode);
                    }
                }
                $childMeta = null;
                foreach (($subformMeta[$containerCode]['children'] ?? []) as $child) {
                    if (($child['fieldId'] ?? '') === $childCode) {
                        $childMeta = $child;
                        break;
                    }
                }
                if ($childMeta === null) {
                    continue;
                }
                $alias = isset($item['alias']) && is_string($item['alias']) ? trim($item['alias']) : '';
                $name = isset($item['fieldName']) && is_string($item['fieldName'])
                    ? trim($item['fieldName'])
                    : '';
                $pendingChildren[$containerCode][$childCode] = [
                    'fieldId' => $childCode,
                    'fieldName' => $alias !== ''
                        ? $alias
                        : ($name !== '' ? $name : (string) ($childMeta['fieldName'] ?? $childCode)),
                    'fieldType' => $childMeta['fieldType'] ?? ($key === 'metrics' ? 'number' : 'text'),
                    'dateFormat' => isset($item['dateFormat']) && is_string($item['dateFormat'])
                        ? $item['dateFormat']
                        : ($childMeta['dateFormat'] ?? null),
                    'numberFormat' => isset($item['numberFormat']) && is_string($item['numberFormat'])
                        ? $item['numberFormat']
                        : ($childMeta['numberFormat'] ?? null),
                ];

                continue;
            }

            foreach (array_keys($pendingChildren) as $pendingCode) {
                $flushSubform($pendingCode);
            }

            $meta = $metaById[$fieldId] ?? null;
            $alias = isset($item['alias']) && is_string($item['alias']) ? trim($item['alias']) : '';
            $name = isset($item['fieldName']) && is_string($item['fieldName'])
                ? trim($item['fieldName'])
                : '';
            $columns[] = [
                'fieldId' => $fieldId,
                'fieldName' => $alias !== '' ? $alias : ($name !== '' ? $name : ($meta['fieldName'] ?? $fieldId)),
                'fieldType' => $meta['fieldType'] ?? ($key === 'metrics' ? 'number' : 'text'),
                'dateFormat' => isset($item['dateFormat']) && is_string($item['dateFormat'])
                    ? $item['dateFormat']
                    : null,
                'numberFormat' => isset($item['numberFormat']) && is_string($item['numberFormat'])
                    ? $item['numberFormat']
                    : null,
            ];
        }

        foreach (array_keys($pendingChildren) as $pendingCode) {
            $flushSubform($pendingCode);
        }

        return $columns;
    }

    /**
     * 明细表的显示顺序独立于 dimensions / metrics 的存储分组，兼容未保存过顺序的旧 Schema。
     *
     * @return list<array<string, mixed>>
     */
    private function orderedTableBindingFields(array $widget): array
    {
        $binding = is_array($widget['dataBinding'] ?? null) ? $widget['dataBinding'] : [];
        $byId = [];
        $fallback = [];
        foreach (['dimensions', 'metrics'] as $key) {
            $list = is_array($binding[$key] ?? null) ? $binding[$key] : [];
            foreach ($list as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $fieldId = isset($item['fieldId']) && is_string($item['fieldId'])
                    ? trim($item['fieldId'])
                    : '';
                if ($fieldId === '' || isset($byId[$fieldId])) {
                    continue;
                }
                $item['__binding_key'] = $key;
                $byId[$fieldId] = $item;
                $fallback[] = $fieldId;
            }
        }

        $style = is_array($widget['style'] ?? null) ? $widget['style'] : [];
        $savedOrder = is_array($style['detailFieldOrder'] ?? null) ? $style['detailFieldOrder'] : [];
        $childOrderMap = is_array($style['subformFieldOrder'] ?? null)
            ? $style['subformFieldOrder']
            : [];
        $ordered = [];
        $used = [];
        $subformItems = [];
        $subformFallback = [];
        foreach ($fallback as $fieldId) {
            if (! str_contains($fieldId, '.')) {
                continue;
            }
            [$containerCode] = explode('.', $fieldId, 2);
            if ($containerCode === '') {
                continue;
            }
            $subformItems[$containerCode][] = $fieldId;
            if (! in_array($containerCode, $subformFallback, true)) {
                $subformFallback[] = $containerCode;
            }
        }
        $appendSubform = function (string $containerCode) use (&$ordered, &$used, $subformItems, $childOrderMap, $byId): void {
            $key = 'subform:'.$containerCode;
            if ($containerCode === '' || isset($used[$key]) || ! isset($subformItems[$containerCode])) {
                return;
            }
            $wanted = is_array($childOrderMap[$containerCode] ?? null)
                ? $childOrderMap[$containerCode]
                : [];
            $children = [];
            foreach ($wanted as $fieldId) {
                if (is_string($fieldId) && in_array($fieldId, $subformItems[$containerCode], true)) {
                    $children[] = $fieldId;
                }
            }
            foreach ($subformItems[$containerCode] as $fieldId) {
                if (! in_array($fieldId, $children, true)) {
                    $children[] = $fieldId;
                }
            }
            $used[$key] = true;
            foreach ($children as $fieldId) {
                if (isset($byId[$fieldId])) {
                    $used[$fieldId] = true;
                    $ordered[] = $byId[$fieldId];
                }
            }
        };
        foreach ($savedOrder as $fieldId) {
            if (! is_string($fieldId)) {
                continue;
            }
            if (str_starts_with($fieldId, 'subform:')) {
                $appendSubform(substr($fieldId, strlen('subform:')));

                continue;
            }
            if (! isset($byId[$fieldId]) || isset($used[$fieldId]) || str_contains($fieldId, '.')) {
                continue;
            }
            $used[$fieldId] = true;
            $ordered[] = $byId[$fieldId];
        }
        foreach ($fallback as $fieldId) {
            if (str_contains($fieldId, '.')) {
                continue;
            }
            if (isset($used[$fieldId])) {
                continue;
            }
            $ordered[] = $byId[$fieldId];
        }
        foreach ($subformFallback as $containerCode) {
            $appendSubform($containerCode);
        }

        return $ordered;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $fieldIds
     * @return array{
     *   root_field_ids: list<string>,
     *   fields: list<array{fieldId: string, fieldName: string, fieldType: string}>,
     *   subform_specs: list<array{container_code: string, container_field_id: string, value_keys: list<string>}>,
     *   subform_meta: array<string, array{fieldId: string, fieldName: string, children: list<array{fieldId: string, fieldName: string, fieldType: string}>}>
     * }
     */
    private function resolveTableFieldBindings(array $meta, array $fieldIds): array
    {
        $items = is_array($meta['items'] ?? null) ? $meta['items'] : [];
        $wanted = array_fill_keys($fieldIds, true);

        /** @var array<string, array{field_id: string, code: string, label: string}> $containersById */
        $containersById = [];
        /** @var array<string, array{field_id: string, code: string, label: string}> $containersByCode */
        $containersByCode = [];
        /** @var array<string, list<array{code: string, label: string, type: string, dotted: string}>> $childrenByContainerId */
        $childrenByContainerId = [];

        foreach ($items as $item) {
            if (! is_array($item) || empty($item['is_subform_container'])) {
                continue;
            }
            $fieldId = isset($item['field_id']) && is_string($item['field_id']) ? trim($item['field_id']) : '';
            $code = '';
            if (isset($item['code']) && is_string($item['code']) && trim($item['code']) !== '') {
                $code = trim($item['code']);
            } elseif ($fieldId !== '') {
                $code = $fieldId;
            }
            if ($fieldId === '' || $code === '') {
                continue;
            }
            $label = isset($item['label']) && is_string($item['label']) ? trim($item['label']) : '';
            $entry = [
                'field_id' => $fieldId,
                'code' => $code,
                'label' => $label !== '' ? $label : $code,
            ];
            $containersById[$fieldId] = $entry;
            $containersByCode[$code] = $entry;
        }

        foreach ($items as $item) {
            if (! is_array($item) || empty($item['selectable']) || ! empty($item['is_subform_container'])) {
                continue;
            }
            $fieldId = isset($item['field_id']) && is_string($item['field_id']) ? trim($item['field_id']) : '';
            $code = '';
            if (isset($item['code']) && is_string($item['code']) && trim($item['code']) !== '') {
                $code = trim($item['code']);
            } elseif ($fieldId !== '') {
                $code = $fieldId;
            }
            if ($fieldId === '' || $code === '') {
                continue;
            }
            $parentId = isset($item['subform_field_id']) && is_string($item['subform_field_id'])
                ? trim($item['subform_field_id'])
                : '';
            if ($parentId === '') {
                continue;
            }
            $parent = $containersById[$parentId] ?? null;
            if ($parent === null) {
                continue;
            }
            $label = isset($item['label']) && is_string($item['label']) ? trim($item['label']) : '';
            $dotted = $parent['code'].'.'.$code;
            $childrenByContainerId[$parentId][] = [
                'code' => $code,
                'label' => $label !== '' ? $label : $code,
                'type' => isset($item['type']) && is_string($item['type']) ? $item['type'] : 'text',
                'dotted' => $dotted,
            ];
        }

        $rootFieldIds = [];
        $fields = $this->buildFieldsFromDisplayMeta($meta, array_values(array_filter(
            $fieldIds,
            static fn ($id) => is_string($id) && $id !== '' && ! str_contains($id, '.')
        )));
        foreach ($fields as $field) {
            $rootFieldIds[] = $field['fieldId'];
        }

        $subformMeta = [];
        $subformSpecs = [];
        foreach ($containersByCode as $code => $container) {
            $selectedChildren = [];
            foreach ($childrenByContainerId[$container['field_id']] ?? [] as $child) {
                if ($wanted !== [] && ! isset($wanted[$child['dotted']])) {
                    continue;
                }
                $selectedChildren[] = [
                    'fieldId' => $child['code'],
                    'fieldName' => $child['label'],
                    'fieldType' => $this->mapFormFieldType($child['type']),
                ];
            }
            if ($selectedChildren === []) {
                continue;
            }
            $subformMeta[$code] = [
                'fieldId' => $code,
                'fieldName' => $container['label'],
                'children' => $selectedChildren,
            ];
            $subformSpecs[] = [
                'container_code' => $code,
                'container_field_id' => $container['field_id'],
                'value_keys' => array_values(array_map(
                    static fn (array $child): string => $child['fieldId'],
                    $selectedChildren
                )),
            ];
        }

        if ($rootFieldIds === [] && $subformSpecs === [] && $fieldIds !== []) {
            foreach ($fieldIds as $fieldId) {
                if (! is_string($fieldId) || $fieldId === '' || str_contains($fieldId, '.')) {
                    continue;
                }
                $rootFieldIds[] = $fieldId;
                $fields[] = [
                    'fieldId' => $fieldId,
                    'fieldName' => $fieldId,
                    'fieldType' => 'text',
                ];
            }
        }

        return [
            'root_field_ids' => array_values(array_unique($rootFieldIds)),
            'fields' => $fields,
            'subform_specs' => $subformSpecs,
            'subform_meta' => $subformMeta,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{fieldId: string, fieldType: string}>  $columns
     * @return array<string, float|int|string|null>
     */
    private function buildTableSummary(array $rows, array $columns): array
    {
        $summary = [];
        foreach ($columns as $column) {
            $fieldId = $column['fieldId'] ?? '';
            if (! is_string($fieldId) || $fieldId === '') {
                continue;
            }
            if (($column['fieldType'] ?? '') === 'subform') {
                $children = is_array($column['children'] ?? null) ? $column['children'] : [];
                foreach ($children as $child) {
                    if (! is_array($child)) {
                        continue;
                    }
                    $childId = $child['fieldId'] ?? '';
                    if (! is_string($childId) || $childId === '') {
                        continue;
                    }
                    $key = $fieldId.'.'.$childId;
                    $sum = 0.0;
                    $hasNumeric = false;
                    foreach ($rows as $row) {
                        $lines = $this->readEmbeddedSubformRows($row, $fieldId);
                        foreach ($lines as $line) {
                            $n = $this->parseDashboardNumber($line[$childId] ?? null);
                            if ($n === null) {
                                continue;
                            }
                            $sum += $n;
                            $hasNumeric = true;
                        }
                    }
                    $summary[$key] = $hasNumeric ? $sum : null;
                }

                continue;
            }
            $sum = 0.0;
            $hasNumeric = false;
            foreach ($rows as $row) {
                $n = $this->parseDashboardNumber($row[$fieldId] ?? null);
                if ($n === null) {
                    continue;
                }
                $sum += $n;
                $hasNumeric = true;
            }
            $summary[$fieldId] = $hasNumeric ? $sum : null;
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return list<array<string, mixed>>
     */
    private function readEmbeddedSubformRows(array $row, string $containerFieldId): array
    {
        $bag = $row['__subforms'] ?? null;
        if (is_array($bag) && isset($bag[$containerFieldId]) && is_array($bag[$containerFieldId])) {
            $out = [];
            foreach ($bag[$containerFieldId] as $line) {
                if (is_array($line)) {
                    $out[] = $line;
                }
            }

            return $out;
        }
        $nested = $row[$containerFieldId] ?? null;
        if (! is_array($nested)) {
            return [];
        }
        $out = [];
        foreach ($nested as $line) {
            if (is_array($line)) {
                $out[] = $line;
            }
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

    /** 区间筛选专用，不改变汇总使用的 parseDashboardNumber。 */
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

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array<string, mixed>>  $filters
     * @return list<array<string, mixed>>
     */
    private function applyRowFilters(array $rows, array $filters): array
    {
        $active = [];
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
            if ($fieldId === '' || $operator === '') {
                continue;
            }
            $next = [
                'fieldId' => $fieldId,
                'operator' => $operator === 'not_empty' ? 'is_not_empty' : $operator,
                'value' => $filter['value'] ?? null,
            ];
            if (($filter['match'] ?? '') === 'number') {
                $next['match'] = 'number';
            }
            $active[] = $next;
        }
        if ($active === []) {
            return $rows;
        }

        return array_values(array_filter(
            $rows,
            function (array $row) use ($active): bool {
                foreach ($active as $filter) {
                    if (! $this->rowMatchesFilter($row, $filter)) {
                        return false;
                    }
                }

                return true;
            }
        ));
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array{fieldId: string, operator: string, value: mixed}  $filter
     */
    private function rowMatchesFilter(array $row, array $filter): bool
    {
        $raw = $row[$filter['fieldId']] ?? null;
        $operator = $filter['operator'];
        $values = $this->normalizeFilterValues($filter['value'] ?? null);
        $text = $this->scalarText($raw);
        if (($filter['match'] ?? '') === 'number'
            && in_array($operator, ['eq', 'neq', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'between'], true)) {
            return $this->rowMatchesNumericFilter($raw, $operator, $values);
        }

        return match ($operator) {
            'is_empty' => $text === '',
            'is_not_empty' => $text !== '',
            'eq' => $text !== '' && in_array($text, $values, true),
            'neq' => $text === '' || ! in_array($text, $values, true),
            'in' => $text !== '' && ($values === [] || in_array($text, $values, true)),
            'not_in' => $text === '' || ! in_array($text, $values, true),
            'contains' => $text !== '' && $values !== [] && str_contains($text, $values[0]),
            'not_contains' => $text === '' || $values === [] || ! str_contains($text, $values[0]),
            'gt', 'gte', 'lt', 'lte' => $this->compareNumericOrDate($raw, $values[0] ?? '', $operator),
            'between' => $this->compareBetween($raw, $values),
            default => true,
        };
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

    private function scalarText(mixed $raw): string
    {
        if ($raw === null) {
            return '';
        }
        if (is_array($raw)) {
            $parts = [];
            foreach ($raw as $item) {
                if (is_scalar($item) && (string) $item !== '') {
                    $parts[] = trim((string) $item);
                }
            }

            return implode(',', $parts);
        }
        if (is_scalar($raw)) {
            return trim((string) $raw);
        }

        return '';
    }

    /**
     * 区间数字比较只接受可解析的有限数值。空值和非数字不是「不等于 0」。
     *
     * @param  list<string>  $values
     */
    private function rowMatchesNumericFilter(mixed $raw, string $operator, array $values): bool
    {
        $current = $this->parseFilterNumber($raw);
        if ($current === null) {
            return false;
        }
        $start = $this->parseFilterNumber($values[0] ?? '');
        $end = $this->parseFilterNumber($values[1] ?? '');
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
            'between' => (($values[0] ?? '') === '' || $start !== null)
                && (($values[1] ?? '') === '' || $end !== null)
                && ($start !== null || $end !== null)
                && ($start === null || $current >= $start)
                && ($end === null || $current <= $end),
            default => false,
        };
    }

    private function compareNumericOrDate(mixed $raw, string $target, string $operator): bool
    {
        if ($target === '') {
            return false;
        }
        $left = is_numeric($raw) ? (float) $raw : null;
        $right = is_numeric($target) ? (float) $target : null;
        if ($left === null || $right === null) {
            $leftTs = strtotime($this->scalarText($raw));
            $rightTs = strtotime($target);
            if ($leftTs === false || $rightTs === false) {
                return false;
            }
            $left = (float) $leftTs;
            $right = (float) $rightTs;
        }

        return match ($operator) {
            'gt' => $left > $right,
            'gte' => $left >= $right,
            'lt' => $left < $right,
            'lte' => $left <= $right,
            default => false,
        };
    }

    /**
     * @param  list<string>  $values
     */
    private function compareBetween(mixed $raw, array $values): bool
    {
        $start = $values[0] ?? '';
        $end = $values[1] ?? '';
        if ($start === '' && $end === '') {
            return true;
        }
        if ($start !== '' && ! $this->compareNumericOrDate($raw, $start, 'gte')) {
            return false;
        }
        if ($end !== '' && ! $this->compareNumericOrDate($raw, $end, 'lte')) {
            return false;
        }

        return true;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortRows(array $rows, string $fieldId, string $order, string $fieldType): array
    {
        $dir = $order === 'asc' ? 1 : -1;
        usort($rows, function (array $left, array $right) use ($fieldId, $dir, $fieldType): int {
            $a = $left[$fieldId] ?? null;
            $b = $right[$fieldId] ?? null;
            if (in_array($fieldType, ['number', 'currency', 'percent'], true)) {
                $cmp = ((float) (is_numeric($a) ? $a : 0)) <=> ((float) (is_numeric($b) ? $b : 0));
            } elseif ($fieldType === 'date') {
                $cmp = (strtotime($this->scalarText($a)) ?: 0) <=> (strtotime($this->scalarText($b)) ?: 0);
            } else {
                $cmp = strcmp($this->scalarText($a), $this->scalarText($b));
            }

            return $cmp * $dir;
        });

        return array_values($rows);
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchDisplayFields(int $companyId, int $systemAppId, int $formColumnId): array
    {
        $r = $this->formsClient($companyId, $systemAppId)->get(
            $this->formsUrl('/api/v1/forms/designer/data-sources/display-fields'),
            [
                'system_id' => $systemAppId,
                'column_id' => $formColumnId,
            ]
        );

        if ($r->failed()) {
            throw new \RuntimeException('读取表单字段失败 HTTP '.$r->status());
        }

        $data = $r->json();

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<string>  $fieldIds
     * @return list<array{fieldId: string, fieldName: string, fieldType: string}>
     */
    private function buildFieldsFromDisplayMeta(array $meta, array $fieldIds): array
    {
        $items = is_array($meta['items'] ?? null) ? $meta['items'] : [];
        $wanted = array_fill_keys($fieldIds, true);
        $out = [];

        foreach ($items as $item) {
            if (! is_array($item) || empty($item['selectable'])) {
                continue;
            }
            if (! empty($item['subform_field_id'])) {
                continue;
            }
            $code = '';
            if (isset($item['code']) && is_string($item['code']) && trim($item['code']) !== '') {
                $code = trim($item['code']);
            } elseif (isset($item['field_id']) && is_string($item['field_id'])) {
                $code = trim($item['field_id']);
            }
            if ($code === '') {
                continue;
            }
            if ($wanted !== [] && ! isset($wanted[$code])) {
                continue;
            }
            $type = isset($item['type']) && is_string($item['type']) ? $item['type'] : 'text';
            $label = isset($item['label']) && is_string($item['label']) ? trim($item['label']) : '';
            $out[] = [
                'fieldId' => $code,
                'fieldName' => $label !== '' ? $label : $code,
                'fieldType' => $this->mapFormFieldType($type),
            ];
        }

        if ($out === [] && $fieldIds !== []) {
            foreach ($fieldIds as $fieldId) {
                $out[] = [
                    'fieldId' => $fieldId,
                    'fieldName' => $fieldId,
                    'fieldType' => 'text',
                ];
            }
        }

        return $out;
    }

    private function mapFormFieldType(string $type): string
    {
        return match (trim($type)) {
            'number', 'currency', 'percent' => $type,
            'date_time', 'datetime', 'date', 'date_range', 'dateRange' => 'date',
            'select', 'multi_select', 'radio', 'checkbox' => 'select',
            'status' => 'status',
            'member', 'member_picker', 'member_multi' => 'member',
            'department', 'department_picker', 'department_multi' => 'department',
            'customer' => 'customer',
            'select_data' => 'relation',
            'subform' => 'subform',
            default => 'text',
        };
    }

    /**
     * @param  list<string>  $fieldIds
     * @param  list<array{fieldId: string, fieldName: string, fieldType: string}>  $fields
     * @return list<string>
     */
    private function resolveAllowedRootKeys(array $fieldIds, array $fields): array
    {
        $keys = $fieldIds;
        foreach ($fields as $field) {
            $keys[] = $field['fieldId'];
        }

        return array_values(array_unique(array_filter($keys, static fn ($k) => is_string($k) && $k !== '')));
    }

    /**
     * @param  list<string>  $fieldIds
     * @param  list<string>  $summaryFieldIds
     * @param  list<array<string, mixed>>  $filters
     * @param  array<string, string>  $fieldTypes
     * @return array{
     *   items: list<array<string, mixed>>,
     *   page: int,
     *   per_page: int,
     *   total: int,
     *   has_more: bool,
     *   summary: array<string, float|int|null>
     * }
     */
    private function callDashboardTableQuery(
        int $companyId,
        int $systemAppId,
        int $definitionId,
        array $fieldIds,
        array $summaryFieldIds,
        int $page,
        int $perPage,
        string $sortField,
        string $sortOrder,
        array $filters,
        array $fieldTypes,
        array $subformSpecs = [],
        ?array $filterGroup = null
    ): array {
        $r = $this->formsClient($companyId, $systemAppId)->post(
            $this->formsUrl('/api/v1/internal/forms/dashboard-query/table'),
            [
                'definition_id' => $definitionId,
                'field_ids' => $fieldIds,
                'summary_field_ids' => $summaryFieldIds,
                'page' => $page,
                'per_page' => $perPage,
                'sort_field' => $sortField !== '' ? $sortField : null,
                'sort_order' => $sortOrder,
                'filters' => $filters,
                'field_types' => $fieldTypes,
                'subform_specs' => $subformSpecs,
                ...($filterGroup !== null ? ['filter_group' => $filterGroup] : []),
                ...($this->jdy2Creators !== null ? ['created_by_in' => $this->jdy2Creators] : []), // jdy2-xj: creators (table)
            ]
        );
        $this->jdy2AssertScoped($r);

        if ($r->failed()) {
            throw new \RuntimeException('仪表盘明细查询失败 HTTP '.$r->status());
        }

        $payload = $r->json();
        if (! is_array($payload)) {
            throw new \RuntimeException('仪表盘明细查询返回异常');
        }

        return [
            'items' => is_array($payload['items'] ?? null) ? array_values($payload['items']) : [],
            'page' => (int) ($payload['page'] ?? $page),
            'per_page' => (int) ($payload['per_page'] ?? $perPage),
            'total' => (int) ($payload['total'] ?? 0),
            'has_more' => ! empty($payload['has_more']),
            'summary' => is_array($payload['summary'] ?? null) ? $payload['summary'] : [],
        ];
    }

    /**
     * @param  list<string>  $fieldIds
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @param  list<array<string, mixed>>  $filters
     * @param  array<string, string>  $fieldTypes
     * @return array{rows: list<array<string, string>>, page: int, per_page: int, has_more: bool}
     */
    private function callDashboardFieldDistinct(
        int $companyId,
        int $systemAppId,
        int $definitionId,
        array $fieldIds,
        array $subformSpecs = [],
        array $filters = [],
        array $fieldTypes = [],
        int $limitPerField = 500,
        int $page = 1,
        string $keyword = ''
    ): array {
        $r = $this->formsClient($companyId, $systemAppId)->post(
            $this->formsUrl('/api/v1/internal/forms/dashboard-query/field-distinct'),
            [
                'definition_id' => $definitionId,
                'field_ids' => $fieldIds,
                'limit_per_field' => $limitPerField,
                'page' => max(1, $page),
                'keyword' => $keyword,
                'subform_specs' => $subformSpecs,
                'filters' => $filters,
                'field_types' => $fieldTypes,
                ...($this->jdy2Creators !== null ? ['created_by_in' => $this->jdy2Creators] : []), // jdy2-xj: creators (options)
            ]
        );
        $this->jdy2AssertScoped($r);

        if ($r->failed()) {
            throw new \RuntimeException('读取筛选选项失败 HTTP '.$r->status());
        }

        $payload = $r->json();
        if (! is_array($payload)) {
            throw new \RuntimeException('筛选选项返回异常');
        }

        $rows = is_array($payload['rows'] ?? null) ? array_values($payload['rows']) : [];

        return [
            'rows' => $rows,
            'page' => max(1, (int) ($payload['page'] ?? $page)),
            'per_page' => max(1, (int) ($payload['per_page'] ?? $limitPerField)),
            'has_more' => (bool) ($payload['has_more'] ?? false),
        ];
    }

    /**
     * @param  list<array{fieldId: string, operator: string, value?: mixed}>  $filters
     * @param  array<string, string>  $fieldTypes
     * @param  list<array{container_code: string, container_field_id: string, value_keys: list<string>}>  $subformSpecs
     * @param  list<array{fieldId: string, dateGranularity?: string, dateFormat?: string}>  $dimensions
     * @param  list<array{fieldId: string, aggregation: string, name?: string}>  $metrics
     * @param  array{mode: string, time_field: string, granularity: string, display: string}  $comparison
     * @param  array{match_mode?: string, filters?: list<array<string, mixed>>}  $filterGroup
     * @return array{
     *   categories: list<string>,
     *   periods: list<array<string, mixed>>,
     *   series: list<array{fieldId: string, name: string, aggregation: string, values: list<float|int|null>, rawValues?: list<float|int|null>, compareValues?: list<float|int|null>, changePercents?: list<float|null>}>,
     *   totals: array<string, float|int>,
     *   comparison: array<string, mixed>
     * }
     */
    private function callDashboardAggregate(
        int $companyId,
        int $systemAppId,
        int $definitionId,
        array $filters,
        array $fieldTypes,
        array $subformSpecs,
        array $dimensions,
        array $metrics,
        string $sort,
        int $limit,
        array $comparison = [],
        array $filterGroup = []
    ): array {
        $r = $this->jdy2Send($companyId, $systemAppId, // jdy2-xj: send together
            $this->formsUrl('/api/v1/internal/forms/dashboard-query/aggregate'),
            [
                'definition_id' => $definitionId,
                'filters' => $filters,
                'field_types' => $fieldTypes,
                'subform_specs' => $subformSpecs,
                'dimensions' => $dimensions,
                'metrics' => $metrics,
                'sort' => $sort,
                'limit' => $limit,
                'comparison' => $comparison,
                'filter_group' => [
                    'match_mode' => ($filterGroup['match_mode'] ?? '') === 'any' ? 'any' : 'all',
                    'filters' => is_array($filterGroup['filters'] ?? null) ? $filterGroup['filters'] : [],
                ],
                ...($this->jdy2Creators !== null ? ['created_by_in' => $this->jdy2Creators] : []), // jdy2-xj: creators (aggregate)
            ]
        );
        $this->jdy2AssertScoped($r);

        if ($r->failed()) {
            $payload = $r->json();
            if (is_array($payload) && ($payload['code'] ?? null) === 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED') {
                throw new \RuntimeException('AGGREGATE_CATEGORY_LIMIT_EXCEEDED');
            }
            $message = is_array($payload) && is_string($payload['message'] ?? null) && trim($payload['message']) !== ''
                ? trim($payload['message'])
                : '仪表盘聚合查询失败 HTTP '.$r->status();
            throw new \RuntimeException($message);
        }

        $payload = $r->json();
        if (! is_array($payload)) {
            throw new \RuntimeException('仪表盘聚合查询返回异常');
        }

        return [
            'categories' => is_array($payload['categories'] ?? null) ? array_values($payload['categories']) : [],
            'periods' => is_array($payload['periods'] ?? null) ? array_values($payload['periods']) : [],
            'series' => is_array($payload['series'] ?? null) ? array_values($payload['series']) : [],
            'totals' => is_array($payload['totals'] ?? null) ? $payload['totals'] : [],
            'comparison' => is_array($payload['comparison'] ?? null) ? $payload['comparison'] : $comparison,
        ];
    }

    /**
     * 数据工厂输出表字段 schema（可信内部调用）。
     *
     * @return array{flow_id: int, flow_name: string, dataset_name: string, last_update_time: string|null, fields: list<array<string, mixed>>}
     */
    private function callDataFactoryFields(int $companyId, int $systemAppId, int $flowId): array
    {
        $r = $this->dataFactoryClient($companyId, $systemAppId)->get(
            $this->dataFactoryUrl('/api/v1/internal/data-factory/dashboard-query/flows/'.$flowId.'/fields'),
            ['app_id' => $systemAppId]
        );

        $payload = $this->unwrapDataFactoryResponse($r, '读取数据流输出表字段失败');

        return [
            'flow_id' => (int) ($payload['flow_id'] ?? $flowId),
            'flow_name' => is_string($payload['flow_name'] ?? null) ? $payload['flow_name'] : '',
            'dataset_name' => is_string($payload['dataset_name'] ?? null) ? $payload['dataset_name'] : '',
            'last_update_time' => is_string($payload['last_update_time'] ?? null) ? $payload['last_update_time'] : null,
            'fields' => is_array($payload['fields'] ?? null) ? array_values($payload['fields']) : [],
            'source_forms' => is_array($payload['source_forms'] ?? null) ? $payload['source_forms'] : null, // jdy2-xj
        ];
    }

    /**
     * 数据工厂输出表数据查询（可信内部调用）。
     *
     * @param  array<string, mixed>  $body
     * @return array{items: list<array<string, mixed>>, page: int, per_page: int, total: int, has_more: bool, fields: list<array<string, mixed>>, dataset_name: string, last_update_time: string|null}
     */
    private function callDataFactoryRows(int $companyId, int $systemAppId, int $flowId, array $body): array
    {
        $r = $this->dataFactoryClient($companyId, $systemAppId)->post(
            $this->dataFactoryUrl('/api/v1/internal/data-factory/dashboard-query/rows'),
            array_merge(['app_id' => $systemAppId, 'flow_id' => $flowId], $body)
        );

        $payload = $this->unwrapDataFactoryResponse($r, '数据流输出表查询失败');

        return [
            'items' => is_array($payload['items'] ?? null) ? array_values($payload['items']) : [],
            'page' => (int) ($payload['page'] ?? 1),
            'per_page' => (int) ($payload['per_page'] ?? 0),
            'total' => (int) ($payload['total'] ?? 0),
            'has_more' => ! empty($payload['has_more']),
            'fields' => is_array($payload['fields'] ?? null) ? array_values($payload['fields']) : [],
            'dataset_name' => is_string($payload['dataset_name'] ?? null) ? $payload['dataset_name'] : '',
            'last_update_time' => is_string($payload['last_update_time'] ?? null) ? $payload['last_update_time'] : null,
        ];
    }

    /**
     * 数据工厂图表聚合：只允许仪表盘已绑定字段 + 关联筛选字段。
     *
     * @param  array<string, mixed>  $widget
     * @param  list<array{fieldId: string, dateGranularity: string, dateFormat: string}>  $dimensions
     * @param  list<array{fieldId: string, aggregation: string, name: string}>  $metrics
     * @param  list<array<string, mixed>>  $effectiveFilters
     * @param  list<string>  $allowFieldIds
     * @param  array{match_mode: string, filters: list<array<string, mixed>>}  $filterGroup
     */
    private function executeDataFactoryWidgetAggregate(
        int $companyId,
        int $systemAppId,
        string $sourceId,
        int $flowId,
        string $widgetId,
        array $widget,
        array $dimensions,
        array $metrics,
        array $effectiveFilters,
        array $allowFieldIds,
        string $sort,
        int $limit,
        array $filterGroup
    ): JsonResponse {
        $schemaFields = $this->callDataFactoryFields($companyId, $systemAppId, $flowId);
        // jdy2-xj: flow aggregate access
        $jdy2Open = $this->jdy2Access->flowIsOpen($schemaFields['source_forms']);
        if (! $this->jdy2All && ! $jdy2Open) {
            throw \App\Support\Jdy2\DashboardAccess::flowDenied();
        }
        $fields = $this->buildDataFactoryFields($schemaFields['fields']);
        $allowedCodes = array_map(static fn (array $f) => $f['fieldId'], $fields);

        foreach ($dimensions as $dimension) {
            $code = $dimension['fieldId'];
            if (! in_array($code, $allowFieldIds, true) || ! in_array($code, $allowedCodes, true)) {
                return response()->json(['message' => '维度字段不在组件允许范围内'], 422);
            }
        }
        foreach ($metrics as $metric) {
            $code = $metric['fieldId'];
            if (! in_array($code, $allowFieldIds, true) || ! in_array($code, $allowedCodes, true)) {
                return response()->json(['message' => '指标字段不在组件允许范围内'], 422);
            }
        }

        $fieldTypeById = [];
        foreach ($fields as $field) {
            $fieldTypeById[$field['fieldId']] = $field['fieldType'];
        }
        $comparison = $this->collectAggregateComparison($widget, $dimensions, $fieldTypeById);
        $sort = $this->applyComparisonSort($widget, $sort, $comparison);
        $allowedFilterCodes = array_values(array_intersect($allowFieldIds, $allowedCodes));
        foreach ($filterGroup['filters'] as $filter) {
            $fieldId = isset($filter['fieldId']) && is_string($filter['fieldId']) ? $filter['fieldId'] : '';
            if ($fieldId !== '' && ! in_array($fieldId, $allowedCodes, true)) {
                return response()->json(['message' => '过滤字段不在数据流输出字段范围内'], 422);
            }
        }

        $dfDimensions = [];
        foreach ($dimensions as $dimension) {
            $dfDimensions[] = [
                'field_code' => $dimension['fieldId'],
                'dateGranularity' => $dimension['dateGranularity'],
                'dateFormat' => $dimension['dateFormat'],
            ];
        }
        $dfMetrics = [];
        foreach ($metrics as $metric) {
            $dfMetrics[] = [
                'field_code' => $metric['fieldId'],
                'aggregation' => $metric['aggregation'],
                'name' => $metric['name'],
            ];
        }

        // jdy2-xj: inference guard (flow)
        // 没有每张来源表单全部数据权限、也不能搭建这个应用的人：不能筛选；数据流可能只取了部分记录，合计也不给（RT4-1、RT4-7）
        if ($this->jdy2All && ! $jdy2Open && ! $this->jdy2Access->unrestricted($systemAppId)) {
            if ($effectiveFilters !== []) {
                throw \App\Support\Jdy2\DashboardAccess::noFilter();
            }
            \App\Support\Jdy2\DashboardAccess::assertTotalOnly($metrics, $filterGroup, true);
        }

        $result = $this->callDataFactoryAggregate(
            $companyId,
            $systemAppId,
            $flowId,
            $this->toDataFactoryFilters($effectiveFilters, $allowedFilterCodes),
            $dfDimensions,
            $dfMetrics,
            $sort,
            $limit,
            $comparison,
            [
                'match_mode' => $filterGroup['match_mode'],
                'filters' => $this->toDataFactoryFilters($filterGroup['filters'], $allowedFilterCodes),
            ]
        );

        $payload = $this->wrapAggregateResponse($widgetId, $sourceId, $result);
        $payload['last_update_time'] = $result['last_update_time'];

        return response()->json($payload);
    }

    /**
     * @param  list<array{field_code: string, operator: string, value?: mixed}>  $filters
     * @param  list<array{field_code: string, dateGranularity?: string, dateFormat?: string}>  $dimensions
     * @param  list<array{field_code: string, aggregation: string, name?: string}>  $metrics
     * @param  array{mode: string, time_field: string, granularity: string, display: string}  $comparison
     * @param  array{match_mode: string, filters: list<array<string, mixed>>}|null  $filterGroup
     * @return array{
     *   categories: list<string>,
     *   periods: list<array<string, mixed>>,
     *   series: list<array<string, mixed>>,
     *   totals: array<string, mixed>,
     *   comparison: array<string, mixed>,
     *   last_update_time: string|null
     * }
     */
    private function callDataFactoryAggregate(
        int $companyId,
        int $systemAppId,
        int $flowId,
        array $filters,
        array $dimensions,
        array $metrics,
        string $sort,
        int $limit,
        array $comparison = [],
        ?array $filterGroup = null
    ): array {
        $r = $this->dataFactoryClient($companyId, $systemAppId)->post(
            $this->dataFactoryUrl('/api/v1/internal/data-factory/dashboard-query/aggregate'),
            [
                'app_id' => $systemAppId,
                'flow_id' => $flowId,
                'filters' => $filters,
                'dimensions' => $dimensions,
                'metrics' => $metrics,
                'sort' => $sort,
                'limit' => $limit,
                'comparison' => $comparison,
                ...($filterGroup !== null ? ['filter_group' => $filterGroup] : []),
            ]
        );

        if ($r->status() === 409) {
            return [
                'categories' => [],
                'periods' => [],
                'series' => [],
                'totals' => [],
                'comparison' => $comparison,
                'last_update_time' => null,
            ];
        }

        $payload = $this->unwrapDataFactoryResponse($r, '数据流图表聚合查询失败');

        return [
            'categories' => is_array($payload['categories'] ?? null) ? array_values($payload['categories']) : [],
            'periods' => is_array($payload['periods'] ?? null) ? array_values($payload['periods']) : [],
            'series' => is_array($payload['series'] ?? null) ? array_values($payload['series']) : [],
            'totals' => is_array($payload['totals'] ?? null) ? $payload['totals'] : [],
            'comparison' => is_array($payload['comparison'] ?? null) ? $payload['comparison'] : $comparison,
            'last_update_time' => is_string($payload['last_update_time'] ?? null)
                ? $payload['last_update_time']
                : null,
        ];
    }

    /**
     * @param  list<string>  $fieldCodes
     * @param  list<array<string, mixed>>  $filters
     * @return array{rows: list<array<string, string>>, page: int, per_page: int, has_more: bool}
     */
    private function callDataFactoryFieldDistinct(
        int $companyId,
        int $systemAppId,
        int $flowId,
        array $fieldCodes,
        array $filters = [],
        int $limitPerField = 200,
        int $page = 1,
        string $keyword = ''
    ): array {
        $r = $this->dataFactoryClient($companyId, $systemAppId)->post(
            $this->dataFactoryUrl('/api/v1/internal/data-factory/dashboard-query/field-distinct'),
            [
                'app_id' => $systemAppId,
                'flow_id' => $flowId,
                'field_codes' => $fieldCodes,
                'filters' => $filters,
                'limit_per_field' => $limitPerField,
                'page' => max(1, $page),
                'keyword' => $keyword,
            ]
        );

        $payload = $this->unwrapDataFactoryResponse($r, '读取数据流筛选选项失败');
        $rows = is_array($payload['rows'] ?? null) ? array_values($payload['rows']) : [];

        return [
            'rows' => $rows,
            'page' => max(1, (int) ($payload['page'] ?? $page)),
            'per_page' => max(1, (int) ($payload['per_page'] ?? $limitPerField)),
            'has_more' => (bool) ($payload['has_more'] ?? false),
        ];
    }

    /**
     * 可接入仪表盘的数据流列表（编辑器数据源下拉）。
     *
     * @return list<array<string, mixed>>
     */
    private function callDataFactoryFlows(int $companyId, int $systemAppId, string $keyword): array
    {
        $r = $this->dataFactoryClient($companyId, $systemAppId)->get(
            $this->dataFactoryUrl('/api/v1/internal/data-factory/dashboard-query/flows'),
            array_filter([
                'app_id' => $systemAppId,
                'keyword' => $keyword !== '' ? $keyword : null,
            ], static fn ($v) => $v !== null)
        );

        $payload = $this->unwrapDataFactoryResponse($r, '读取数据流列表失败');

        return is_array($payload['items'] ?? null) ? array_values($payload['items']) : [];
    }

    /**
     * datafactory-service 把「输出表不可用」作为 409 返回，这里转成可展示的空态提示。
     *
     * @return array<string, mixed>
     */
    private function unwrapDataFactoryResponse(Response $r, string $fallback): array
    {
        $payload = $r->json();

        if ($r->failed()) {
            if (is_array($payload) && ($payload['code'] ?? null) === 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED') {
                throw new \RuntimeException('AGGREGATE_CATEGORY_LIMIT_EXCEEDED');
            }
            $message = is_array($payload) && is_string($payload['message'] ?? null) && trim($payload['message']) !== ''
                ? trim($payload['message'])
                : $fallback.' HTTP '.$r->status();
            throw new \RuntimeException($message);
        }

        if (! is_array($payload)) {
            throw new \RuntimeException($fallback);
        }

        return $payload;
    }

    /**
     * @param  list<string>  $allowedKeys
     * @return list<array<string, mixed>>
     */
    private function fetchAllInstanceRows(
        int $companyId,
        int $systemAppId,
        int $definitionId,
        array $allowedKeys
    ): array {
        $rows = [];
        $page = 1;
        $lastPage = 1;

        while ($page <= $lastPage && $page <= self::MAX_PAGES) {
            $r = $this->formsClient($companyId, $systemAppId)->get(
                $this->formsUrl('/api/v1/forms/instances'),
                [
                    'definition_id' => $definitionId,
                    'page' => $page,
                    'per_page' => self::PAGE_SIZE,
                ]
            );

            if ($r->failed()) {
                throw new \RuntimeException('读取表单实例失败 HTTP '.$r->status());
            }

            $payload = $r->json();
            if (! is_array($payload)) {
                break;
            }

            $items = is_array($payload['items'] ?? null) ? $payload['items'] : [];
            $pagination = is_array($payload['pagination'] ?? null) ? $payload['pagination'] : [];
            $lastPage = max(1, (int) ($pagination['last_page'] ?? 1));

            foreach ($items as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $root = is_array($item['root_values'] ?? null) ? $item['root_values'] : [];
                $rows[] = $this->projectRow($root, $allowedKeys);
            }

            if ($items === []) {
                break;
            }
            $page += 1;
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $root
     * @param  list<string>  $allowedKeys
     * @return array<string, mixed>
     */
    private function projectRow(array $root, array $allowedKeys): array
    {
        if ($allowedKeys === []) {
            return [];
        }
        $out = [];
        foreach ($allowedKeys as $key) {
            if (array_key_exists($key, $root)) {
                $out[$key] = $root[$key];
            }
        }

        return $out;
    }

    private function ensureContext(Request $request): ?JsonResponse
    {
        if (config('atomic.mode') !== 'remote') {
            return response()->json([
                'message' => 'Dashboard runtime query requires atomic.mode=remote.',
            ], 501);
        }

        $companyId = (int) $request->attributes->get('company_id', 0);
        $userId = (int) $request->attributes->get('user_id', 0);
        if ($companyId <= 0 || $userId <= 0) {
            return response()->json([
                'code' => 'MISSING_AUTH_CONTEXT',
                'message' => __('api.missing_auth_context'),
            ], 401);
        }

        // jdy2-xj: viewer init
        $this->jdy2Access = new \App\Support\Jdy2\DashboardAccess($request);
        $this->jdy2Creators = null;
        $this->jdy2All = false;
        $this->jdy2Along = null;

        return null;
    }

    /** jdy2-xj：受限的查看人看不到的记录，各来自多少个提交人（RT4-10）。$seen 是他能看到的创建人，空 = 一条也看不到 */
    private function jdy2Submitters(int $companyId, int $systemAppId, int $definitionId, array $fieldTypes, array $subformSpecs, array $filterGroup, array $fieldIds, array $seen): array
    {
        $r = $this->jdy2Send($companyId, $systemAppId, $this->formsUrl('/api/v1/internal/forms/dashboard-query/aggregate'), [
            'definition_id' => $definitionId,
            'field_types' => $fieldTypes,
            'subform_specs' => $subformSpecs,
            'filter_group' => [
                'match_mode' => ($filterGroup['match_mode'] ?? '') === 'any' ? 'any' : 'all',
                'filters' => is_array($filterGroup['filters'] ?? null) ? $filterGroup['filters'] : [],
            ],
            'jdy2_submitters' => ['fields' => $fieldIds, 'seen' => array_values(array_unique(array_map('intval', $seen)))],
        ]);
        $people = $r->successful() ? $r->json('submitters') : null;
        if (! is_array($people) || count($people) !== count($fieldIds)) {
            // 表单服务还是老版本或者出错：数不出人数就不给数
            throw new \App\Support\Jdy2\DashboardLimitedException('暂时不能核对这个图表统计了多少人的数据，请稍后重试', 503, 'DASHBOARD_ACCESS_UNAVAILABLE');
        }

        return array_map('intval', array_values($people));
    }

    /** jdy2-xj：要了范围，表单服务却没说按范围查过（两边版本不一致），不给数 */
    private function jdy2AssertScoped(Response $r): void
    {
        if ($this->jdy2Creators !== null && $r->successful() && $r->json('scope_applied') !== true) {
            throw new \App\Support\Jdy2\DashboardLimitedException('表单服务暂时不能按数据权限查询，请稍后重试', 502, 'DASHBOARD_ACCESS_UNAVAILABLE');
        }
    }

    private function companyClient(int $companyId, int $userId): PendingRequest
    {
        return Http::timeout(20)->acceptJson()->withHeaders([
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ]);
    }

    private function formsClient(int $companyId, int $systemAppId): PendingRequest
    {
        // 不带 X-Form-Access-Enforce：forms-service 按全量栏目数据返回（与 datafactory Cube 一致）。
        return Http::timeout(30)->acceptJson()->withHeaders([
            'X-Company-Id' => (string) $companyId,
            'X-System-Id' => (string) $systemAppId,
        ]);
    }

    private function companyUrl(string $path): string
    {
        return rtrim((string) config('atomic.company_url'), '/').$path;
    }

    private function formsUrl(string $path): string
    {
        return rtrim((string) config('atomic.forms_url'), '/').$path;
    }

    /**
     * 数据工厂可信内部调用：与 forms 同一套约定（网关已校验仪表盘权限，不再带用户数据权限头）。
     * app_id 与仪表盘 systemAppId 对齐，datafactory 侧按 company_id + app_id 隔离。
     */
    private function dataFactoryClient(int $companyId, int $systemAppId): PendingRequest
    {
        return Http::timeout(30)->acceptJson()->asJson()->withHeaders([
            'X-Company-Id' => (string) $companyId,
            'X-System-Id' => (string) $systemAppId,
        ]);
    }

    private function dataFactoryUrl(string $path): string
    {
        return rtrim((string) config('atomic.data_factory_url'), '/').$path;
    }
}
