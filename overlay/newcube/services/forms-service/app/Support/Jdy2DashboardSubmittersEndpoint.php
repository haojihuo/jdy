<?php

namespace App\Support;

use App\Domain\Forms\FormDashboardQueryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * jdy2 overlay（XJ，RT4-10）：内部聚合接口带了 jdy2_submitters 时走这里，回受限查看人看不到的记录各来自多少个提交人。
 * 回 {submitters: [每个字段的人数], scope_applied: true}。
 */
final class Jdy2DashboardSubmittersEndpoint
{
    public static function handle(Request $request, FormDashboardQueryService $queries): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $data = $request->validate([
            'definition_id' => 'required|integer|min:1',
            'field_types' => 'sometimes|array',
            'subform_specs' => 'sometimes|array',
            'filter_group' => 'sometimes|array',
            'jdy2_submitters' => 'required|array',
            'jdy2_submitters.fields' => 'required|array|min:1|max:50',
            'jdy2_submitters.fields.*' => 'required|string|max:128',
            'jdy2_submitters.seen' => 'present|array|max:20000',
            'jdy2_submitters.seen.*' => 'integer',
        ]);
        if ($companyId <= 0) {
            return response()->json(['message' => '缺少企业信息'], 422);
        }
        try {
            $queries->limitToCreators(null);
            $people = $queries->jdy2Submitters($companyId, (int) $data['definition_id'], (int) $request->headers->get('X-System-Id', 0),
                $data['field_types'] ?? [], $data['subform_specs'] ?? [], $data['filter_group'] ?? [],
                array_values($data['jdy2_submitters']['fields']), array_values($data['jdy2_submitters']['seen']));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            if ($e->getMessage() === 'JDY2_COUNTS_TIMEOUT') {
                return response()->json(['code' => 'JDY2_COUNTS_TIMEOUT', 'message' => '统计超时'], 503);
            }
            throw $e;
        }

        return response()->json(['submitters' => $people, 'scope_applied' => true]);
    }
}
