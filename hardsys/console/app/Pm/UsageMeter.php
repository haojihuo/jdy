<?php

namespace App\Pm;

use App\Billing\QuotaClient;
use App\Billing\Scenes;
use App\Models\HsModelCall;
use App\Models\HsPmSession;
use App\Models\HsSearchLog;
use Illuminate\Support\Facades\DB;

/**
 * 费用与用量（里程碑第 2 批第 7 条）：按阶段 / 模型统计 token、调用数、耗时，检索次数；工作台「用量」页可见。
 * 点数（企业 AI 额度）来自 ai-service 记账时回写的 hs_model_calls.points；企业本月余额问 ai-service。
 */
final class UsageMeter
{
    public function __construct(private readonly ?QuotaClient $quota = null) {}

    /** @return array<string, mixed> */
    public function forSession(HsPmSession $s): array
    {
        $byStage = HsModelCall::query()->where('run_id', $s->id)->where('purpose', 'research')
            ->select('stage', 'model', DB::raw('COUNT(*) as calls'), DB::raw('SUM(prompt_tokens) as prompt_tokens'), DB::raw('SUM(completion_tokens) as completion_tokens'), DB::raw('SUM(reasoning_tokens) as reasoning_tokens'), DB::raw('SUM(duration_ms) as duration_ms'), DB::raw("SUM(CASE WHEN status='error' THEN 1 ELSE 0 END) as errors"), DB::raw('SUM(COALESCE(points, 0)) as points'))
            ->groupBy('stage', 'model')->orderBy('stage')->get()
            ->map(fn ($r): array => ['stage' => $r->stage, 'scene' => Scenes::fromStage((string) $r->stage), 'model' => $r->model, 'calls' => (int) $r->calls, 'prompt_tokens' => (int) $r->prompt_tokens, 'completion_tokens' => (int) $r->completion_tokens, 'reasoning_tokens' => (int) $r->reasoning_tokens, 'duration_ms' => (int) $r->duration_ms, 'errors' => (int) $r->errors, 'points' => round((float) $r->points, 2)])
            ->all();
        $searches = HsSearchLog::query()->where('session_id', $s->id)->count();
        $scrubbed = HsSearchLog::query()->where('session_id', $s->id)->where('scrubbed', true)->count();
        $tot = ['calls' => 0, 'prompt_tokens' => 0, 'completion_tokens' => 0, 'reasoning_tokens' => 0, 'duration_ms' => 0, 'errors' => 0, 'points' => 0.0];
        $byScene = [];
        foreach ($byStage as $r) {
            foreach ($tot as $k => $v) {
                $tot[$k] += $r[$k];
            }
            $byScene[$r['scene']] = round(($byScene[$r['scene']] ?? 0) + $r['points'], 2);
        }
        $tot['points'] = round($tot['points'], 2);
        arsort($byScene);

        return [
            'session_id' => $s->id,
            'status' => $s->status,
            'started_at' => $s->started_at?->toIso8601String(),
            'elapsed_s' => $s->started_at ? $s->started_at->diffInSeconds($s->finished_at ?? now()) : 0,
            'stats' => $s->statsArray(),
            'budget' => Research\Budget::of($s),
            'total' => $tot,
            'by_stage' => $byStage,
            'by_scene' => $byScene,
            'scene_labels' => Scenes::LABELS,
            'searches' => $searches,
            'searches_scrubbed' => $scrubbed,
            'system' => $this->forSystem((int) $s->system_id),
            'quota' => $this->quota?->summary((int) $s->company_id),
        ];
    }

    /** 这个系统累计（跨会话 / 原型 / 流水线）：点数、调用数、未记账的调用数 @return array{points: float, calls: int, unbilled: int} */
    public function forSystem(int $systemId): array
    {
        $r = HsModelCall::query()->where('system_id', $systemId)->where('status', 'ok')
            ->selectRaw('COUNT(*) as calls, SUM(COALESCE(points, 0)) as points, SUM(CASE WHEN billed_at IS NULL AND company_id IS NOT NULL THEN 1 ELSE 0 END) as unbilled')->first();

        return ['points' => round((float) ($r->points ?? 0), 2), 'calls' => (int) ($r->calls ?? 0), 'unbilled' => (int) ($r->unbilled ?? 0)];
    }
}
