<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Stages\OutlineService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Concerns\StartsTurns;
use App\Http\Presenters\GenerationPresenter;
use App\Jobs\RunOutlineJob;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 阶段 3：应用名与栏目树。
 *
 * GET  /sessions/{id}/outline   取当前栏目树
 * POST /sessions/{id}/outline   触发生成
 * PUT  /sessions/{id}/outline   提交人工编辑后的整棵树，可同时确认
 */
class OutlineController extends Controller
{
    use ResolvesRequestContext, StartsTurns;

    public function __construct(
        private readonly OutlineService $outline,
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function show(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model),
                'outline' => $this->presenter->outline($this->blueprints->latest($model), $model),
            ],
        ]);
    }

    public function generate(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        // 目录确认卡上换了规模档（精简 / 标准 / 完整）：按这一档重新规划目录，只花目录这一段
        $size = $request->validate(['size' => ['sometimes', 'nullable', 'string', 'in:lite,standard,full']])['size'] ?? null;

        // 工作台：后台回合直播（每个模块一条 JSON 流）；浏览器拿 202 后去订阅 /events/stream
        if ($this->wantsTurn($request, $model)) {
            $started = $this->startTurn(
                $model,
                'outline',
                '规划目录',
                fn (AiGenSession $s) => RunOutlineJob::dispatch($s->id, $this->userId($request), $size),
            );

            $model->refresh();
            $latest = $this->blueprints->latestRecord($model);

            return response()->json([
                'data' => [
                    'session' => $this->presenter->session($model),
                    'turn' => $started['turn'],
                    'started' => $started['started'],
                    'version' => $latest?->version,
                    'outline' => $latest !== null ? $this->presenter->outline($this->blueprints->latest($model), $model) : null,
                ],
            ], 202);
        }

        $record = $this->outline->generate($model, $size);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'outline' => $this->presenter->outline($this->blueprints->latest($model), $model),
            ],
        ]);
    }

    public function update(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        $data = $request->validate([
            'app_name' => ['sometimes', 'string', 'max:50'],
            'columns' => ['required', 'array', 'min:1'],
            'columns.*.key' => ['sometimes', 'nullable', 'string', 'max:64'],
            'columns.*.name' => ['required', 'string', 'max:100'],
            'columns.*.node_type' => ['required', 'string', 'in:group,form,flow_form'],
            'columns.*.parent_key' => ['sometimes', 'nullable', 'string', 'max:64'],
            'columns.*.module' => ['sometimes', 'nullable', 'string', 'max:64'],
            'columns.*.purpose' => ['sometimes', 'nullable', 'string', 'max:200'],
            'columns.*.needs_print' => ['sometimes', 'boolean'],
            'confirm' => ['sometimes', 'boolean'],
        ]);

        $record = $this->outline->updateColumns(
            $model,
            $data['columns'],
            $data['app_name'] ?? null,
            (bool) ($data['confirm'] ?? false),
            $this->userId($request),
        );

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'outline' => $this->presenter->outline($this->blueprints->latest($model), $model),
            ],
        ]);
    }
}
