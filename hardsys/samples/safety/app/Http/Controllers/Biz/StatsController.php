<?php

namespace App\Http\Controllers\Biz;

use App\Hs\Hs;
use App\Models\Hazard;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;

/** 统计：按 hazard.stats 的数据范围汇总（员工看本部门，管理员看全企业）。 */
class StatsController extends Controller
{
    public function overview(): JsonResponse
    {
        // 聚合用底层查询（不要水合成模型，模型的 appends 需要完整列）
        $base = Hs::scopeQuery(Hazard::query(), 'hazard.stats')->toBase();
        $today = now()->toDateString();

        $byStatus = (clone $base)->select('status', DB::raw('count(*) as n'))->groupBy('status')->pluck('n', 'status')->all();
        $byLevel = (clone $base)->select('level', DB::raw('count(*) as n'))->groupBy('level')->pluck('n', 'level')->all();
        $byDept = (clone $base)->select('dept_id', DB::raw('count(*) as total'),
            DB::raw("sum(case when status in ('reported','rectifying','rejected') then 1 else 0 end) as open"),
            DB::raw("sum(case when status = 'reviewed' then 1 else 0 end) as closed"))
            ->groupBy('dept_id')->orderByDesc('total')->get();
        $overdue = (clone $base)->whereIn('status', ['reported', 'rectifying', 'rejected'])->whereDate('rectify_deadline', '<', $today)->count();
        $total = array_sum($byStatus);
        $closed = (int) ($byStatus['reviewed'] ?? 0);

        $trend = (clone $base)->where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->select(DB::raw('date(created_at) as d'), DB::raw('count(*) as n'))->groupBy('d')->orderBy('d')->pluck('n', 'd')->all();

        return response()->json([
            'total' => $total,
            'open' => $total - $closed,
            'closed' => $closed,
            'overdue' => $overdue,
            'close_rate' => $total > 0 ? round($closed / $total * 100, 1) : 0,
            'by_status' => array_map(fn ($k) => ['status' => $k, 'text' => Hazard::STATUSES[$k], 'n' => (int) ($byStatus[$k] ?? 0)], array_keys(Hazard::STATUSES)),
            'by_level' => array_map(fn ($k) => ['level' => $k, 'text' => Hazard::LEVELS[$k], 'n' => (int) ($byLevel[$k] ?? 0)], array_keys(Hazard::LEVELS)),
            'by_dept' => $byDept,
            'trend' => $trend,
            'scope' => Hs::scope('hazard.stats'),
        ]);
    }
}
