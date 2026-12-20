<?php

namespace App\Http\Controllers;

use App\Domain\Forms\FormDashboardQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 仪表盘展示态内部查询：不解析 X-Form-Access-Enforce，由网关校验仪表盘查看权后调用。
 */
class FormDashboardQueryInternalController extends Controller
{
    public function __construct(
        private readonly FormDashboardQueryService $queries
    ) {}

    public function tablePage(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'created_by_in' => 'sometimes|array', 'created_by_in.*' => 'integer', // jdy2-xj
            'definition_id' => ['required', 'integer', 'min:1'],
            'field_ids' => 'sometimes|array',
            'field_ids.*' => 'required|string|max:128',
            'summary_field_ids' => 'sometimes|array',
            'summary_field_ids.*' => 'string|max:128',
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:200',
            'sort_field' => 'sometimes|nullable|string|max:128',
            'sort_order' => 'sometimes|nullable|string|in:asc,desc',
            'filters' => 'sometimes|array',
            'filters.*.fieldId' => 'required_with:filters|string|max:128',
            'filters.*.operator' => 'required_with:filters|string|max:32',
            'filters.*.value' => 'sometimes|nullable',
            'filters.*.match' => 'sometimes|in:number',
            'filter_group' => 'sometimes|array|required_array_keys:match_mode,filters',
            'filter_group.match_mode' => 'required_with:filter_group|string|in:all,any',
            'filter_group.filters' => 'sometimes|array',
            'filter_group.filters.*.fieldId' => 'required|string|max:128',
            'filter_group.filters.*.operator' => 'required|string|max:32',
            'filter_group.filters.*.value' => 'sometimes|nullable',
            'filter_group.filters.*.match' => 'sometimes|in:number',
            'field_types' => 'sometimes|array',
            'subform_specs' => 'sometimes|array',
            'subform_specs.*.container_code' => 'required_with:subform_specs|string|max:128',
            'subform_specs.*.container_field_id' => 'required_with:subform_specs|string|max:128',
            'subform_specs.*.value_keys' => 'required_with:subform_specs|array|min:1',
            'subform_specs.*.value_keys.*' => 'required|string|max:128',
        ]);

        $fieldIds = array_values($validated['field_ids'] ?? []);
        $subformSpecs = is_array($validated['subform_specs'] ?? null) ? $validated['subform_specs'] : [];
        if ($fieldIds === [] && $subformSpecs === []) {
            return response()->json(['message' => 'field_ids or subform_specs is required'], 422);
        }

        $this->queries->limitToCreators($validated['created_by_in'] ?? null); // jdy2-xj: before query
        try { // jdy2-xj
            $result = $this->queries->queryTablePage(
                $companyId,
                (int) $validated['definition_id'],
                (int) $request->headers->get('X-System-Id', 0),
                $fieldIds,
                array_values($validated['summary_field_ids'] ?? []),
                (int) ($validated['page'] ?? 1),
                (int) ($validated['per_page'] ?? 100),
                isset($validated['sort_field']) && is_string($validated['sort_field'])
                    ? trim($validated['sort_field'])
                    : '',
                ($validated['sort_order'] ?? null) === 'asc' ? 'asc' : 'desc',
                is_array($validated['filters'] ?? null) ? $validated['filters'] : [],
                is_array($validated['field_types'] ?? null) ? $validated['field_types'] : [],
                $subformSpecs,
                $validated['filter_group'] ?? []
            );
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
                return response()->json(['message' => $msg], 503);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'dashboard query failed', 'error' => $e->getMessage()], 500);
        }

        return response()->json($result + ['scope_applied' => true]); // jdy2-xj
    }

    public function fieldDistinct(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'created_by_in' => 'sometimes|array', 'created_by_in.*' => 'integer', // jdy2-xj
            'definition_id' => ['required', 'integer', 'min:1'],
            'field_ids' => 'required|array|min:1',
            'field_ids.*' => 'required|string|max:128',
            'limit_per_field' => 'sometimes|integer|min:1|max:500',
            'page' => 'sometimes|integer|min:1',
            'keyword' => 'sometimes|nullable|string|max:100',
            'filters' => 'sometimes|array',
            'filters.*.fieldId' => 'required_with:filters|string|max:128',
            'filters.*.operator' => 'required_with:filters|string|max:32',
            'filters.*.value' => 'sometimes|nullable',
            'filters.*.match' => 'sometimes|in:number',
            'field_types' => 'sometimes|array',
            'subform_specs' => 'sometimes|array',
            'subform_specs.*.container_code' => 'required_with:subform_specs|string|max:128',
            'subform_specs.*.container_field_id' => 'required_with:subform_specs|string|max:128',
            'subform_specs.*.value_keys' => 'required_with:subform_specs|array|min:1',
            'subform_specs.*.value_keys.*' => 'required|string|max:128',
        ]);

        $limit = (int) ($validated['limit_per_field'] ?? 500);
        $page = max(1, (int) ($validated['page'] ?? 1));
        $keyword = isset($validated['keyword']) && is_string($validated['keyword']) ? trim($validated['keyword']) : '';
        $this->queries->limitToCreators($validated['created_by_in'] ?? null); // jdy2-xj: before query (distinct)
        try {  // jdy2-xj
            $rows = $this->queries->queryFieldDistinctRows(
                $companyId,
                (int) $validated['definition_id'],
                (int) $request->headers->get('X-System-Id', 0),
                array_values($validated['field_ids']),
                $limit + 1,
                is_array($validated['subform_specs'] ?? null) ? $validated['subform_specs'] : [],
                is_array($validated['filters'] ?? null) ? $validated['filters'] : [],
                is_array($validated['field_types'] ?? null) ? $validated['field_types'] : [],
                ($page - 1) * $limit,
                $keyword
            );
        } catch (\RuntimeException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
                return response()->json(['message' => $msg], 503);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'dashboard distinct failed', 'error' => $e->getMessage()], 500);
        }

        $hasMore = count($rows) > $limit;

        return response()->json([
            'rows' => $hasMore ? array_slice($rows, 0, $limit) : $rows,
            'page' => $page,
            'per_page' => $limit,
            'has_more' => $hasMore, // jdy2-xj
            'scope_applied' => true, // jdy2-xj
        ]);
    }

    public function aggregate(Request $request): JsonResponse
    {
        // jdy2-xj: count requests
        if ($request->has('count_requests')) {
            return \App\Support\Jdy2DashboardCountsEndpoint::handle($request, $this->queries);
        }
        // jdy2-xj: submitters
        if ($request->has('jdy2_submitters')) {
            return \App\Support\Jdy2DashboardSubmittersEndpoint::handle($request, $this->queries);
        }
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return \Newcube\Nacos\Api\ApiError::json('MISSING_COMPANY_ID', 'api.missing_company_id', 422);
        }

        $validated = $request->validate([
            'created_by_in' => 'sometimes|array', 'created_by_in.*' => 'integer', // jdy2-xj
            'definition_id' => ['required', 'integer', 'min:1'],
            'filters' => 'sometimes|array',
            'filters.*.fieldId' => 'required_with:filters|string|max:128',
            'filters.*.operator' => 'required_with:filters|string|max:32',
            'filters.*.value' => 'sometimes|nullable',
            'filters.*.match' => 'sometimes|in:number',
            'filter_group' => 'sometimes|array|required_array_keys:match_mode,filters',
            'filter_group.match_mode' => 'required_with:filter_group|string|in:all,any',
            'filter_group.filters' => 'sometimes|array',
            'filter_group.filters.*.fieldId' => 'required|string|max:128',
            'filter_group.filters.*.operator' => 'required|string|max:32',
            'filter_group.filters.*.value' => 'sometimes|nullable',
            'filter_group.filters.*.match' => 'sometimes|in:number',
            'field_types' => 'sometimes|array',
            'subform_specs' => 'sometimes|array',
            'subform_specs.*.container_code' => 'required_with:subform_specs|string|max:128',
            'subform_specs.*.container_field_id' => 'required_with:subform_specs|string|max:128',
            'subform_specs.*.value_keys' => 'required_with:subform_specs|array|min:1',
            'subform_specs.*.value_keys.*' => 'required|string|max:128',
            'dimensions' => 'sometimes|array|max:2',
            'dimensions.*.fieldId' => 'required_with:dimensions|string|max:128',
            'dimensions.*.dateGranularity' => 'sometimes|nullable|string|max:32',
            'dimensions.*.dateFormat' => 'sometimes|nullable|string|max:64',
            'metrics' => 'required|array|min:1',
            'metrics.*.fieldId' => 'required|string|max:128',
            'metrics.*.aggregation' => 'sometimes|nullable|string|max:32',
            'metrics.*.name' => 'sometimes|nullable|string|max:128',
            'sort' => 'sometimes|nullable|string|max:32',
            'limit' => 'sometimes|integer|min:0|max:2000',
            'comparison' => 'sometimes|array',
            'comparison.mode' => 'sometimes|nullable|string|max:16',
            'comparison.time_field' => 'sometimes|nullable|string|max:128',
            'comparison.timeField' => 'sometimes|nullable|string|max:128',
            'comparison.granularity' => 'sometimes|nullable|string|max:32',
            'comparison.display' => 'sometimes|nullable|string|max:16',
        ]);

        $this->queries->limitToCreators($validated['created_by_in'] ?? null); // jdy2-xj: before query
        try { // jdy2-xj
            $result = $this->queries->queryAggregate(
                $companyId,
                (int) $validated['definition_id'],
                (int) $request->headers->get('X-System-Id', 0),
                is_array($validated['filters'] ?? null) ? $validated['filters'] : [],
                is_array($validated['field_types'] ?? null) ? $validated['field_types'] : [],
                is_array($validated['subform_specs'] ?? null) ? $validated['subform_specs'] : [],
                is_array($validated['dimensions'] ?? null) ? $validated['dimensions'] : [],
                array_values($validated['metrics']),
                isset($validated['sort']) && is_string($validated['sort']) ? $validated['sort'] : 'metric_desc',
                (int) ($validated['limit'] ?? 0),
                is_array($validated['comparison'] ?? null) ? $validated['comparison'] : [],
                is_array($validated['filter_group'] ?? null) ? $validated['filter_group'] : []
            );
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED') {
                return response()->json([
                    'code' => 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED',
                    'message' => '聚合分类过多，请缩小筛选范围或设置 TopN',
                ], 422);
            }
            $msg = $e->getMessage();
            if (str_contains($msg, 'disabled') || str_contains($msg, 'not installed')) {
                return response()->json(['message' => $msg], 503);
            }

            throw $e;
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json(['message' => 'dashboard aggregate failed', 'error' => $e->getMessage()], 500);
        }

        return response()->json($result + ['scope_applied' => true]); // jdy2-xj
    }
}
