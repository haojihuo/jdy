<?php

namespace App\Http\Controllers;

use App\Billing\UsageContext;
use App\Domain\Generation\DemoData\DemoDataService;
use App\Domain\Generation\Import\ImportRunService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Newcube\Nacos\Api\ApiError;

/**
 * 演示数据。调用方是网关的 SeedDemoDataJob，不是浏览器。
 *
 * POST /sessions/{id}/demo-runs           领取一趟（返回 run + 填表计划 + id_map）
 * POST /sessions/{id}/demo-data/rows      给一张表单编几行
 * 进度与收尾复用 import-runs/{run} 的 PATCH / finish。
 */
class DemoDataController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly DemoDataService $demo,
        private readonly ImportRunService $runs,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function claim(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        \App\Domain\CubeBuild\BoundSession::assertFree((int) $model->company_id, (int) $model->id);
        $run = $this->runs->claimDemo($model, $this->userId($request));

        return response()->json([
            'data' => [
                'run' => $this->presenter->importRun($run),
                'session' => $this->presenter->session($model->refresh()),
                'plan' => $this->demo->plan($model),
            ],
        ]);
    }

    public function rows(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        // 内部回报接口没有 X-Company-Id：记账上下文从会话取（演示数据的模型调用算该企业的）
        UsageContext::current()->set((int) $model->company_id, $this->userId($request) ?: (int) $model->user_id, UsageContext::SCENE_DEMO, 'gen_session', (int) $model->id);

        $data = $request->validate([
            'form_key' => ['required', 'string', 'max:120'],
            'count' => ['sometimes', 'integer', 'min:1', 'max:'.DemoDataService::MAX_ROWS],
            'parent_samples' => ['sometimes', 'array'],
            'hint' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        try {
            $result = $this->demo->rows(
                $model,
                (string) $data['form_key'],
                is_array($data['parent_samples'] ?? null) ? $data['parent_samples'] : [],
                (int) ($data['count'] ?? DemoDataService::DEFAULT_ROWS),
                (string) ($data['hint'] ?? ''),
            );
        } catch (InvalidArgumentException $e) {
            return ApiError::json('DEMO_FORM_NOT_FOUND', $e->getMessage(), 422);
        }

        return response()->json(['data' => $result]);
    }
}
