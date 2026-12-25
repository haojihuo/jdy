<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay 新增文件（系统关闭与删除，契约 product/60 §3.3）：本企业哪些数据流用了这个系统的表单。只读。
 * GET /api/v1/internal/jdy2/system-flows?system_id=  头 X-Company-Id
 */
class Jdy2SystemFlowsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $company = (int) $request->header('X-Company-Id');
        $system = (int) $request->query('system_id');
        if ($company <= 0 || $system <= 0) {
            return response()->json(['message' => 'company and system_id required'], 422);
        }
        // 数据源编码固定是 cube_<系统号>_<栏目号>
        $names = DB::table('df_flows as f')->where('f.company_id', $company)->whereExists(static fn ($q) => $q->selectRaw('1')->from('df_node_input_config as i')
            ->join('df_data_sources as s', 's.id', '=', 'i.data_source_id')->whereColumn('i.flow_id', 'f.id')->where('s.company_id', $company)->where('s.source_code', 'like', 'cube\_'.$system.'\_%'))
            ->orderBy('f.id')->pluck('f.flow_name')->all();

        return response()->json(['count' => count($names), 'items' => array_slice(array_map('strval', $names), 0, 20)], 200, [], JSON_UNESCAPED_UNICODE);
    }
}
