<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Pipeline\PipelineService;
use App\Domain\Generation\StudioCaps;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 工作台画布的读接口。
 *
 * GET /sessions/{id}/studio       一次拿走右侧画布要渲染的全部内容
 * GET /sessions/{id}/studio-caps  这个人在这个会话里能用什么（模型、小工具、数据、附件…）
 */
class StudioController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
        private readonly PipelineService $pipeline,
        private readonly StudioCaps $caps,
    ) {}

    public function caps(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        if (! $model->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        $role = $request->attributes->get('ai_role');

        return response()->json(['data' => $this->caps->for($model, $this->userId($request), is_string($role) ? $role : null)]);
    }

    public function show(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        if (! $model->isStudio()) {
            throw StageConflictException::studioOnly();
        }

        // 后台生成进程失联而相位还卡在「生成中」的会话，在用户打开画布这一刻放出来
        if ($this->pipeline->healStale($model)) {
            $model->refresh();
        }

        return response()->json([
            'data' => $this->presenter->studio($model, $this->blueprints->latest($model)),
        ]);
    }
}
