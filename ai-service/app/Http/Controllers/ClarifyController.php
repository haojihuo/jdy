<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Stages\ClarifyService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Concerns\StartsTurns;
use App\Http\Presenters\GenerationPresenter;
use App\Jobs\RunClarifyJob;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 阶段 1-2：需求澄清。
 *
 * POST   /sessions/{id}/clarify          触发生成模块清单 + 问卷
 * GET    /sessions/{id}/clarify          取当前的模块清单 + 问卷 + 已填答案
 * POST   /sessions/{id}/clarify/answers  回填勾选结果，默认同时确认并进入下一阶段
 *
 * 工作台会话（studio）的 generate / answers(confirm) 返回 202 并开一个后台回合，
 * 过程通过 GET /sessions/{id}/events/stream 直播；带 sync=1 仍同步执行。
 */
class ClarifyController extends Controller
{
    use ResolvesRequestContext, StartsTurns;

    public function __construct(
        private readonly ClarifyService $clarify,
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function generate(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        if ($model->isBlank()) {
            throw new StageConflictException('请先说说您想做什么系统。', 422);
        }

        $data = $request->validate([
            // 用户看过第一版结果后想补充几句，再重新生成
            'supplement' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        // 工作台：丢给后台回合，过程走 /events/stream 直播；浏览器拿 202 后去订阅
        if ($this->wantsTurn($request, $model)) {
            $started = $this->startTurn(
                $model,
                'clarify',
                '理解需求',
                fn (AiGenSession $s) => RunClarifyJob::dispatch($s->id, $this->userId($request), RunClarifyJob::ACTION_GENERATE, $data['supplement'] ?? null),
            );

            return $this->turnResponse($model, $started);
        }

        $record = $this->clarify->generate($model, $data['supplement'] ?? null);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'clarify' => $this->presenter->clarify($this->blueprints->latest($model)),
            ],
        ]);
    }

    /** @param array{turn: array<string, mixed>|null, started: bool} $started */
    private function turnResponse(AiGenSession $model, array $started): JsonResponse
    {
        $model->refresh();
        $latest = $this->blueprints->latestRecord($model);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model),
                'turn' => $started['turn'],
                'started' => $started['started'],
                // sync 队列（测试）下任务已经跑完，顺手把结果带上；真实队列下这里是上一版
                'version' => $latest?->version,
                'clarify' => $latest !== null ? $this->presenter->clarify($this->blueprints->latest($model)) : null,
            ],
        ], 202);
    }

    public function show(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model),
                'clarify' => $this->presenter->clarify($this->blueprints->latest($model)),
            ],
        ]);
    }

    public function answers(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            'selected_module_keys' => ['required', 'array', 'min:1'],
            'selected_module_keys.*' => ['required', 'string', 'max:64'],
            'answers' => ['sometimes', 'array'],
            'confirm' => ['sometimes', 'boolean'],
        ]);

        $confirm = (bool) ($data['confirm'] ?? true);

        // 工作台：答案先同步落库（校验不过要立刻 422 给用户看），确认动作改成后台回合：
        // 需求复核 → 明确就接着规划目录；不明确出追问卡
        if ($confirm && $this->wantsTurn($request, $model)) {
            $this->clarify->submitAnswers(
                $model,
                $data['selected_module_keys'],
                $data['answers'] ?? [],
                false,
                $this->userId($request),
            );

            $started = $this->startTurn(
                $model,
                'review',
                '复核需求',
                fn (AiGenSession $s) => RunClarifyJob::dispatch($s->id, $this->userId($request), RunClarifyJob::ACTION_REVIEW),
            );

            return $this->turnResponse($model, $started);
        }

        $record = $this->clarify->submitAnswers(
            $model,
            $data['selected_module_keys'],
            $data['answers'] ?? [],
            $confirm,
            $this->userId($request),
        );

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'clarify' => $this->presenter->clarify($this->blueprints->latest($model)),
            ],
        ]);
    }

    /**
     * 一键采用专家的推荐答案。
     *
     * 默认不确认：采用之后用户多半还要回头改那几道他真有主意的题。
     */
    public function adoptRecommended(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            'confirm' => ['sometimes', 'boolean'],
        ]);

        $confirm = (bool) ($data['confirm'] ?? false);

        // 工作台里「采用推荐并确认」同样要过需求复核
        if ($confirm && $this->wantsTurn($request, $model)) {
            $this->clarify->adoptRecommended($model, false, $this->userId($request));

            $started = $this->startTurn(
                $model,
                'review',
                '复核需求',
                fn (AiGenSession $s) => RunClarifyJob::dispatch($s->id, $this->userId($request), RunClarifyJob::ACTION_REVIEW),
            );

            return $this->turnResponse($model, $started);
        }

        $record = $this->clarify->adoptRecommended($model, $confirm, $this->userId($request));

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'clarify' => $this->presenter->clarify($this->blueprints->latest($model)),
            ],
        ]);
    }
}
