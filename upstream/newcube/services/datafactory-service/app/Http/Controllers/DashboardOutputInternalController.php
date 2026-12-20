<?php

namespace App\Http\Controllers;

use App\Services\Dashboard\DashboardOutputQueryService;
use App\Services\Flow\FlowOutputDataUnavailableException;
use App\Support\DataFactoryCompany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 仪表盘内部调用：读数据工厂输出表（最近一次物化结果）。
 *
 * 与 forms-service 的 /internal/forms/dashboard-query/* 同一套约定：
 * 由网关校验仪表盘查看/搭建权限后调用，本服务只做企业 + app_id + 字段白名单校验，
 * 不解析用户对数据工厂的操作权限，也不接受物理表名或 SQL 片段。
 */
class DashboardOutputInternalController extends Controller
{
    public function __construct(
        private readonly DashboardOutputQueryService $queries
    ) {}

    /** 可接入仪表盘的数据流（已发布 + 有最近一次成功物化输出）。 */
    public function flows(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'keyword' => ['nullable', 'string', 'max:128'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $items = $this->queries->listFlows(
            (int) $validated['app_id'],
            DataFactoryCompany::idOrFail($request),
            trim((string) ($validated['keyword'] ?? '')),
            (int) ($validated['limit'] ?? 200)
        );

        return response()->json(['items' => $items]);
    }

    /** 输出表字段 schema：field_code / field_name / field_type。 */
    public function fields(Request $request, int $flowId): JsonResponse
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
        ]);

        return $this->guard(fn () => response()->json($this->queries->fields(
            (int) $validated['app_id'],
            $flowId,
            DataFactoryCompany::idOrFail($request)
        )));
    }

    /** 输出表数据查询：field_codes / filters / sort / page / per_page / latest_n。 */
    public function rows(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'flow_id' => ['required', 'integer', 'min:1'],
            'field_codes' => ['sometimes', 'array'],
            'field_codes.*' => ['required', 'string', 'max:128'],
            'filters' => ['sometimes', 'array'],
            'filters.*.field_code' => ['required_with:filters', 'string', 'max:128'],
            'filters.*.operator' => ['required_with:filters', 'string', 'max:32'],
            'filters.*.value' => ['sometimes', 'nullable'],
            'filters.*.match' => ['sometimes', 'in:number'],
            'filter_group' => ['sometimes', 'array', 'required_array_keys:match_mode,filters'],
            'filter_group.match_mode' => ['required_with:filter_group', 'string', 'in:all,any'],
            'filter_group.filters' => ['sometimes', 'array'],
            'filter_group.filters.*.field_code' => ['required', 'string', 'max:128'],
            'filter_group.filters.*.operator' => ['required', 'string', 'max:32'],
            'filter_group.filters.*.value' => ['sometimes', 'nullable'],
            'filter_group.filters.*.match' => ['sometimes', 'in:number'],
            'sort_field' => ['sometimes', 'nullable', 'string', 'max:128'],
            'sort_order' => ['sometimes', 'nullable', 'string', 'in:asc,desc'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:'.DashboardOutputQueryService::MAX_PER_PAGE],
            'latest_n' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.DashboardOutputQueryService::MAX_LATEST_N],
        ]);

        return $this->guard(fn () => response()->json($this->queries->rows(
            (int) $validated['app_id'],
            (int) $validated['flow_id'],
            DataFactoryCompany::idOrFail($request),
            array_values($validated['field_codes'] ?? []),
            array_values($validated['filters'] ?? []),
            isset($validated['sort_field']) && is_string($validated['sort_field'])
                ? trim($validated['sort_field'])
                : '',
            ($validated['sort_order'] ?? null) === 'asc' ? 'asc' : 'desc',
            (int) ($validated['page'] ?? 1),
            (int) ($validated['per_page'] ?? 100),
            (int) ($validated['latest_n'] ?? 0),
            $validated['filter_group'] ?? null
        )));
    }

    /** 筛选组件下拉：按字段去重取值，逐字段限量。 */
    public function fieldDistinct(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'flow_id' => ['required', 'integer', 'min:1'],
            'field_codes' => ['required', 'array', 'min:1'],
            'field_codes.*' => ['required', 'string', 'max:128'],
            'filters' => ['sometimes', 'array'],
            'filters.*.field_code' => ['required_with:filters', 'string', 'max:128'],
            'filters.*.operator' => ['required_with:filters', 'string', 'max:32'],
            'filters.*.value' => ['sometimes', 'nullable'],
            'filters.*.match' => ['sometimes', 'in:number'],
            'limit_per_field' => ['sometimes', 'integer', 'min:1', 'max:'.DashboardOutputQueryService::MAX_DISTINCT_PER_FIELD],
            'page' => ['sometimes', 'integer', 'min:1'],
            'keyword' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $limit = (int) ($validated['limit_per_field'] ?? 200);
        $page = max(1, (int) ($validated['page'] ?? 1));
        $keyword = isset($validated['keyword']) && is_string($validated['keyword']) ? trim($validated['keyword']) : '';

        return $this->guard(function () use ($request, $validated, $limit, $page, $keyword) {
            $rows = $this->queries->fieldDistinct(
                (int) $validated['app_id'],
                (int) $validated['flow_id'],
                DataFactoryCompany::idOrFail($request),
                array_values($validated['field_codes']),
                array_values($validated['filters'] ?? []),
                $limit + 1,
                ($page - 1) * $limit,
                $keyword
            );
            $hasMore = count($rows) > $limit;

            return response()->json([
                'rows' => $hasMore ? array_slice($rows, 0, $limit) : $rows,
                'page' => $page,
                'per_page' => $limit,
                'has_more' => $hasMore,
            ]);
        });
    }

    /**
     * 通用聚合：筛选 → group by → 指标 → 排序 → TopN。
     * 同比/环比时额外返回 periods 与 series.rawValues/compareValues/changePercents。
     */
    public function aggregate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'app_id' => ['required', 'integer', 'min:1'],
            'flow_id' => ['required', 'integer', 'min:1'],
            'filters' => ['sometimes', 'array'],
            'filters.*.field_code' => ['required_with:filters', 'string', 'max:128'],
            'filters.*.operator' => ['required_with:filters', 'string', 'max:32'],
            'filters.*.value' => ['sometimes', 'nullable'],
            'filters.*.match' => ['sometimes', 'in:number'],
            'filter_group' => ['sometimes', 'array', 'required_array_keys:match_mode,filters'],
            'filter_group.match_mode' => ['required_with:filter_group', 'string', 'in:all,any'],
            'filter_group.filters' => ['sometimes', 'array'],
            'filter_group.filters.*.field_code' => ['required', 'string', 'max:128'],
            'filter_group.filters.*.operator' => ['required', 'string', 'max:32'],
            'filter_group.filters.*.value' => ['sometimes', 'nullable'],
            'filter_group.filters.*.match' => ['sometimes', 'in:number'],
            'dimensions' => ['sometimes', 'array', 'max:2'],
            'dimensions.*.field_code' => ['sometimes', 'nullable', 'string', 'max:128'],
            'dimensions.*.fieldId' => ['sometimes', 'nullable', 'string', 'max:128'],
            'dimensions.*.dateGranularity' => ['sometimes', 'nullable', 'string', 'max:32'],
            'dimensions.*.dateFormat' => ['sometimes', 'nullable', 'string', 'max:64'],
            'metrics' => ['required', 'array', 'min:1'],
            'metrics.*.field_code' => ['sometimes', 'nullable', 'string', 'max:128'],
            'metrics.*.fieldId' => ['sometimes', 'nullable', 'string', 'max:128'],
            'metrics.*.aggregation' => ['sometimes', 'nullable', 'string', 'max:32'],
            'metrics.*.name' => ['sometimes', 'nullable', 'string', 'max:128'],
            'sort' => ['sometimes', 'nullable', 'string', 'max:32'],
            'limit' => ['sometimes', 'integer', 'min:0', 'max:'.DashboardOutputQueryService::MAX_AGGREGATE_CATEGORIES],
            'comparison' => ['sometimes', 'array'],
            'comparison.mode' => ['sometimes', 'nullable', 'string', 'max:16'],
            'comparison.time_field' => ['sometimes', 'nullable', 'string', 'max:128'],
            'comparison.timeField' => ['sometimes', 'nullable', 'string', 'max:128'],
            'comparison.granularity' => ['sometimes', 'nullable', 'string', 'max:32'],
            'comparison.display' => ['sometimes', 'nullable', 'string', 'max:16'],
        ]);

        return $this->guard(fn () => response()->json($this->queries->aggregate(
            (int) $validated['app_id'],
            (int) $validated['flow_id'],
            DataFactoryCompany::idOrFail($request),
            array_values($validated['filters'] ?? []),
            array_values($validated['dimensions'] ?? []),
            array_values($validated['metrics']),
            isset($validated['sort']) && is_string($validated['sort']) ? $validated['sort'] : 'metric_desc',
            (int) ($validated['limit'] ?? 0),
            is_array($validated['comparison'] ?? null) ? $validated['comparison'] : [],
            is_array($validated['filter_group'] ?? null) ? $validated['filter_group'] : null
        )));
    }

    /**
     * 输出表不可用 → 409（可预期空态），字段/算子非法 → 422，其余按 500。
     *
     * @param  callable(): JsonResponse  $run
     */
    private function guard(callable $run): JsonResponse
    {
        try {
            return $run();
        } catch (FlowOutputDataUnavailableException $e) {
            return response()->json([
                'code' => 'DATA_FACTORY_OUTPUT_UNAVAILABLE',
                'message' => $e->getMessage() !== '' ? $e->getMessage() : '数据流暂无输出数据',
            ], 409);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED') {
                return response()->json([
                    'code' => 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED',
                    'message' => '聚合分类过多，请缩小筛选范围或设置 TopN',
                ], 422);
            }

            return response()->json([
                'message' => '数据工厂输出表查询失败',
                'error' => $e->getMessage(),
            ], 500);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => '数据工厂输出表查询失败',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
