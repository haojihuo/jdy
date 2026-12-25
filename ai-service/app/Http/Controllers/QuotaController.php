<?php

namespace App\Http\Controllers;

use App\Billing\Points;
use App\Domain\CubeBuild\BoundSession;
use App\Billing\QuotaReservations;
use App\Billing\QuotaService;
use App\Billing\UsageContext;
use App\Infrastructure\DeepSeek\TokenUsage;
use App\Models\AiExpertKnowledge;
use App\Models\AiGenSession;
use App\Models\AiInsightTurn;
use App\Models\AiReport;
use App\Models\AiUsageLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;

/**
 * 套餐 AI 额度视图。
 *
 *  GET  /api/v1/ai/quota            当前企业本月：上限 / 已用 / 剩余 / 分场景 / 近 6 个月（任何有 AI 权限的成员可看）
 *  GET  /api/v1/ai/quota/ledger     当前企业用量明细（倒序分页，可按 period / scene 过滤）
 *  GET  /api/v1/ai/internal/usage   同一份数据，给网关套餐中心聚合用（X-Ai-Internal-Token + X-Company-Id）
 *  POST /api/v1/ai/internal/usage   别的服务（写死系统 hardsys 控制面）把一次模型调用记进同一本账（X-Ai-Internal-Token），回算好的点数
 */
class QuotaController extends Controller
{
    public function __construct(
        private readonly QuotaService $quota,
        private readonly Points $points,
        private readonly QuotaReservations $reservations,
    ) {}

    public function record(Request $request): JsonResponse
    {
        $data = $request->validate([
            'company_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:0'],
            'scene' => ['required', 'string', Rule::in(array_keys(UsageContext::SCENE_LABELS))],
            'ref_type' => ['nullable', 'string', 'max:32'],
            'ref_id' => ['nullable', 'integer', 'min:0'],
            'model' => ['required', 'string', 'max:64'],
            'prompt_tokens' => ['required', 'integer', 'min:0'],
            'completion_tokens' => ['required', 'integer', 'min:0'],
            'cache_hit_tokens' => ['nullable', 'integer', 'min:0'],
            // 补报历史调用时带上发生时间（记到当时的自然月）；不带 = 现在
            'at' => ['nullable', 'date'],
        ]);
        // completion_tokens 按 OpenAI 兼容口径已含思考 token（completion_tokens_details.reasoning_tokens 是其子集），不再另加
        $prompt = (int) $data['prompt_tokens'];
        $completion = (int) $data['completion_tokens'];
        $usage = new TokenUsage($prompt, $completion, $prompt + $completion, (int) ($data['cache_hit_tokens'] ?? 0));
        if ($usage->totalTokens <= 0) {
            return response()->json(['data' => ['recorded' => false, 'points' => 0.0]]);
        }
        $now = isset($data['at']) ? Carbon::parse((string) $data['at'])->min(now()) : now();
        $row = AiUsageLedger::query()->create([
            'company_id' => (int) $data['company_id'],
            'user_id' => ($data['user_id'] ?? 0) > 0 ? (int) $data['user_id'] : null,
            'period' => QuotaService::period($now),
            'scene' => $data['scene'],
            'ref_type' => $data['ref_type'] ?? null,
            'ref_id' => ($data['ref_id'] ?? 0) > 0 ? (int) $data['ref_id'] : null,
            'model' => mb_substr((string) $data['model'], 0, 64),
            'prompt_tokens' => $usage->promptTokens,
            'completion_tokens' => $usage->completionTokens,
            'total_tokens' => $usage->totalTokens,
            'cache_hit_tokens' => $usage->cacheHitTokens,
            'multiplier' => $this->points->multiplier((string) $data['model']),
            'points' => $this->points->calculate($usage, (string) $data['model']),
            'created_at' => $now,
        ]);
        Cache::forget(QuotaService::usedCacheKey($row->company_id, $row->period));
        $this->reservations->settle((int) $row->company_id, (float) $row->points);

        return response()->json(['data' => [
            'recorded' => true, 'id' => $row->id, 'points' => (float) $row->points, 'multiplier' => (float) $row->multiplier,
            'period' => $row->period, 'tokens_per_point' => $this->points->tokensPerPoint(),
        ]], 201);
    }

    public function me(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少企业上下文'], 401);
        }

        return response()->json(['data' => $this->present($companyId, true)]);
    }

    /**
     * GET /api/v1/ai/quota/ledger?period=2026-11&page=1&per_page=20
     * 当前企业的用量明细（一行 = 一次模型调用），倒序分页；给小程序「AI 点数」账单与 PC 用量页用。
     * 关联对象标题（搭建会话的系统名 / 问数的问题 / 报告标题 / 专家知识）顺手带上，便于展示。
     */
    public function ledger(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        if ($companyId <= 0) {
            return response()->json(['code' => 'MISSING_AUTH_CONTEXT', 'message' => '缺少企业上下文'], 401);
        }
        $data = $request->validate([
            'period' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
            'scene' => ['nullable', 'string', Rule::in(array_keys(UsageContext::SCENE_LABELS))],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = AiUsageLedger::query()->where('company_id', $companyId);
        if (! empty($data['period'])) {
            $query->where('period', $data['period']);
        }
        if (! empty($data['scene'])) {
            $query->where('scene', $data['scene']);
        }
        $paginator = $query->orderByDesc('created_at')->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 20), ['*'], 'page', (int) ($data['page'] ?? 1));

        /** @var \Illuminate\Support\Collection<int, AiUsageLedger> $rows */
        $rows = $paginator->getCollection();
        $titles = $this->refTitles($companyId, $rows);
        // 同事用 AI 鼠标搭、自己又没权限看的会话：点数照列，标题和编号不给（S11 复测 2）
        $hidden = BoundSession::unreadable($companyId, max(0, (int) $request->headers->get('X-User-Id', 0)), $rows->where('ref_type', 'gen_session')->pluck('ref_id')->filter()->map(static fn ($id) => (int) $id)->unique()->values()->all());
        // R1：会话只给创建人——别人的会话点数照列，标题和编号不给
        $genIds = $rows->where('ref_type', 'gen_session')->pluck('ref_id')->filter()->map(static fn ($id) => (int) $id)->unique()->values()->all();
        if ($genIds !== []) {
            $notMine = \App\Models\AiGenSession::withTrashed()->where('company_id', $companyId)->whereIn('id', $genIds)
                ->where('user_id', '!=', max(0, (int) $request->headers->get('X-User-Id', 0)))->pluck('id')->map(static fn ($id) => (int) $id)->all();
            $hidden = array_values(array_unique(array_merge($hidden, $notMine)));
        }

        $items = $rows->map(static fn (AiUsageLedger $r): array => ($r->ref_type === 'gen_session' && in_array((int) $r->ref_id, $hidden, true) ? ['ref_hidden' => true] : []) + [
            'id' => (int) $r->id,
            'period' => (string) $r->period,
            'scene' => (string) $r->scene,
            'scene_label' => UsageContext::sceneLabels()[$r->scene] ?? UsageContext::SCENE_LABELS[UsageContext::SCENE_OTHER],
            'ref_type' => $r->ref_type,
            'ref_id' => $r->ref_id !== null && ! ($r->ref_type === 'gen_session' && in_array((int) $r->ref_id, $hidden, true)) ? (int) $r->ref_id : null,
            'title' => $r->ref_type === 'gen_session' && in_array((int) $r->ref_id, $hidden, true) ? null : ($titles[$r->ref_type.'#'.$r->ref_id] ?? null),
            'model' => (string) $r->model,
            'total_tokens' => (int) $r->total_tokens,
            'cache_hit_tokens' => (int) $r->cache_hit_tokens,
            'multiplier' => (float) $r->multiplier,
            'points' => round((float) $r->points, 2),
            'user_id' => $r->user_id !== null ? (int) $r->user_id : null,
            'created_at' => $r->created_at?->toDateTimeString(),
        ])
            // R1 复测 L1：别人会话的行只留点数和时间，来源类型和是谁用的也不给
            ->map(static fn (array $i): array => isset($i['ref_hidden']) ? ['ref_type' => null, 'user_id' => null] + $i : $i)
            ->values()->all();

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'tokens_per_point' => $this->points->tokensPerPoint(),
            ],
        ]);
    }

    /**
     * 按 ref_type 批量查关联对象的标题；只查当前企业的，查不到就没有。
     *
     * @param  \Illuminate\Support\Collection<int, AiUsageLedger>  $rows
     * @return array<string, string>
     */
    private function refTitles(int $companyId, $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if ($r->ref_type !== null && $r->ref_id !== null) {
                $ids[$r->ref_type][] = (int) $r->ref_id;
            }
        }
        $out = [];
        $pick = static function (iterable $models, string $type, callable $title) use (&$out): void {
            foreach ($models as $m) {
                $t = trim((string) $title($m));
                if ($t !== '') {
                    $out[$type.'#'.$m->id] = mb_substr($t, 0, 80);
                }
            }
        };
        if (! empty($ids['gen_session'])) {
            $pick(AiGenSession::query()->where('company_id', $companyId)->whereIn('id', $ids['gen_session'])->get(['id', 'system_name', 'title', 'intent_text']),
                'gen_session', static fn ($m) => $m->system_name ?: ($m->title ?: $m->intent_text));
        }
        if (! empty($ids['insight_turn'])) {
            $pick(AiInsightTurn::query()->where('company_id', $companyId)->whereIn('id', $ids['insight_turn'])->get(['id', 'question']),
                'insight_turn', static fn ($m) => $m->question);
        }
        if (! empty($ids['report'])) {
            $pick(AiReport::query()->where('company_id', $companyId)->whereIn('id', $ids['report'])->get(['id', 'title']),
                'report', static fn ($m) => $m->title);
        }
        if (! empty($ids['knowledge'])) {
            $pick(AiExpertKnowledge::query()->whereIn('id', $ids['knowledge'])->get(['id', 'title']),
                'knowledge', static fn ($m) => $m->title);
        }

        return $out;
    }

    public function internal(Request $request): JsonResponse
    {
        $companyId = (int) $request->headers->get('X-Company-Id', (string) $request->query('company_id', '0'));
        if ($companyId <= 0) {
            return response()->json(['code' => 'MISSING_COMPANY_ID', 'message' => 'company_id required'], 422);
        }

        return response()->json(['data' => $this->present($companyId, $request->boolean('scenes'))]);
    }

    /** @return array<string, mixed> */
    private function present(int $companyId, bool $detail): array
    {
        $summary = $this->quota->summary($companyId, $detail);
        $summary['scene_labels'] = UsageContext::sceneLabels();
        if ($detail) {
            $summary['months'] = $this->quota->months($companyId, 6);
        }

        return $summary;
    }
}
