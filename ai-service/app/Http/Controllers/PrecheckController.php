<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Stages\PrecheckService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 阶段 7：导入前校验。
 *
 * GET  /sessions/{id}/precheck          上次的校验报告
 * POST /sessions/{id}/precheck          重新跑一遍校验
 * POST /sessions/{id}/precheck/confirm  确认报告，进入导入
 */
class PrecheckController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly PrecheckService $precheck,
        private readonly BlueprintRepository $blueprints,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function show(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model),
                'precheck' => $this->presenter->precheck($this->blueprints->latest($model)),
            ],
        ]);
    }

    public function run(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $record = $this->precheck->run($model, $this->userId($request));

        return response()->json([
            'data' => [
                'session' => $this->presenter->session($model->refresh()),
                'version' => $record->version,
                'precheck' => $this->presenter->precheck($this->blueprints->latest($model)),
            ],
        ]);
    }

    public function confirm(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $updated = $this->precheck->confirm($model, $this->userId($request));

        return response()->json(['data' => $this->presenter->session($updated)]);
    }
}
