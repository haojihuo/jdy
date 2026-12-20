<?php

namespace App\Domain\PlatformContent\Http;

use App\Domain\PlatformContent\ContentException;
use App\Http\Controllers\Controller;
use App\Models\AiExpert;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台后台 X4：行业专家与知识包的平台入口（A4 §2.5「统计哪些企业在用哪个包」）。
 * 编辑 / 编译 / 激活 / 命中测试仍走原 experts/* 接口（平台企业超管写内置专家，AiAccessControl 盖平台头）；这里只补用量统计。
 */
class ExpertsUsageController extends Controller
{
    use PlatformAdminGate;

    public function usage(Request $request): JsonResponse
    {
        try {
            $this->assertPlatformAdmin($request);
        } catch (ContentException $e) {
            return $e->toResponse();
        }

        $days = max(1, min(3650, (int) $request->query('days', 90)));
        $since = now()->subDays($days);
        $experts = AiExpert::query()->whereNull('company_id')->orderBy('sort_order')->orderBy('id')->get();
        $ids = $experts->pluck('id')->all();

        $rows = $ids === [] ? collect() : DB::table('ai_gen_sessions')
            ->whereIn('expert_id', $ids)
            ->where('created_at', '>=', $since)
            ->groupBy('expert_id', 'expert_pack_version')
            ->select('expert_id', 'expert_pack_version', DB::raw('COUNT(*) AS sessions'), DB::raw('COUNT(DISTINCT company_id) AS companies'), DB::raw('MAX(created_at) AS last_used_at'))
            ->get();
        $companies = $ids === [] ? collect() : DB::table('ai_gen_sessions')
            ->whereIn('expert_id', $ids)
            ->where('created_at', '>=', $since)
            ->groupBy('expert_id')
            ->select('expert_id', DB::raw('COUNT(DISTINCT company_id) AS companies'))
            ->pluck('companies', 'expert_id');

        $out = [];
        foreach ($experts as $e) {
            $mine = $rows->where('expert_id', $e->id);
            $out[] = [
                'id' => $e->id,
                'code' => $e->code,
                'name' => $e->name,
                'status' => $e->status,
                'current_pack_version' => $e->currentPack()?->version,
                'sessions' => (int) $mine->sum('sessions'),
                'companies' => (int) ($companies[$e->id] ?? 0),
                'last_used_at' => $mine->max('last_used_at'),
                'by_version' => $mine->sortByDesc('expert_pack_version')->map(static fn ($r): array => [
                    'version' => $r->expert_pack_version !== null ? (int) $r->expert_pack_version : null,
                    'sessions' => (int) $r->sessions,
                    'companies' => (int) $r->companies,
                ])->values()->all(),
            ];
        }

        return response()->json(['data' => ['days' => $days, 'experts' => $out]]);
    }
}
