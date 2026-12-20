<?php

namespace App\Support;

use App\Domain\Forms\FormDashboardQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * jdy2 overlay（XJ）：内部聚合接口带了 count_requests 时走这里，一次回好几组条数。网关自 RT4-7（XJ 第四轮）起不再调用，留着不影响别的取数，下次整理时可以连同 patches.d/99z-xj-dashboard.mjs 里接它的两处一起去掉。
 * 回 {results: [{totals, groups}]}；results 为 null 表示用到了子表，调用方按原来的办法一组一组数。
 */
final class Jdy2DashboardCountsEndpoint
{
    public static function handle(Request $request, FormDashboardQueryService $queries): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $data = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'field_types' => 'sometimes|array',
            'filter_group' => 'sometimes|array',
            'count_fields' => 'required|array|min:1|max:50',
            'count_fields.*' => 'required|string|max:128',
            'count_requests' => 'required|array|min:1|max:30',
            'count_requests.*.filters' => 'sometimes|array',
            'count_requests.*.dimensions' => 'sometimes|array|max:2',
        ]);
        if ($companyId <= 0) {
            return response()->json(['message' => '缺少企业信息'], 422);
        }
        try {
            $queries->limitToCreators(null);
            $results = $queries->jdy2Counts($companyId, (int) $data['definition_id'], (int) $request->headers->get('X-System-Id', 0),
                $data['field_types'] ?? [], $data['filter_group'] ?? [], array_values($data['count_fields']), array_values($data['count_requests']));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            return match ($e->getMessage()) {
                'AGGREGATE_CATEGORY_LIMIT_EXCEEDED' => response()->json(['code' => 'AGGREGATE_CATEGORY_LIMIT_EXCEEDED', 'message' => '聚合分类过多，请缩小筛选范围或设置 TopN'], 422),
                'JDY2_COUNTS_TIMEOUT' => response()->json(['code' => 'JDY2_COUNTS_TIMEOUT', 'message' => '统计超时'], 503),
                default => throw $e,
            };
        }

        return response()->json(['results' => $results]);
    }
}
