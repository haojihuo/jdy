<?php

namespace App\Http\Controllers;

use App\Domain\Generation\Review\ReviewService;
use App\Http\Concerns\ResolvesRequestContext;
use App\Http\Presenters\GenerationPresenter;
use App\Models\AiGenSession;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 生成后的检查器（E3）。只提醒，不拦发布；这里的接口都不调模型。
 *
 * GET  /sessions/{id}/review          当前还没处理的
 * POST /sessions/{id}/review/dismiss  不用管（keys）
 * POST /sessions/{id}/review/restore  把「不用管」的都找回来
 * POST /sessions/{id}/review/fix      一键修（keys），存成新的一版，可撤回
 */
class ReviewController extends Controller
{
    use ResolvesRequestContext;

    public function __construct(
        private readonly ReviewService $review,
        private readonly GenerationPresenter $presenter,
    ) {}

    public function show(Request $request, int $session): JsonResponse
    {
        return response()->json(['data' => ['review' => ReviewService::of($this->findSession($request, $session))]]);
    }

    public function dismiss(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $this->review->dismiss($model, $this->keys($request));

        return $this->back($model);
    }

    public function restore(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $this->review->restore($model);

        return $this->back($model);
    }

    public function fix(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $result = $this->review->fix($model, $this->keys($request), $this->userId($request));

        return $this->back($model->refresh(), ['fixed' => $result['fixed']]);
    }

    /** 「先发布，有问题的先不建」：只存一版不带问题部分的蓝图，不在这里发布 */
    public function skip(Request $request, int $session): JsonResponse
    {
        $model = $this->findSession($request, $session);
        $result = $this->review->skipBroken($model, $this->userId($request));

        return $this->back($model->refresh(), ['removed' => $result['removed']]);
    }

    /** @return list<string> */
    private function keys(Request $request): array
    {
        $data = $request->validate(['keys' => ['required', 'array', 'min:1', 'max:200'], 'keys.*' => ['required', 'string', 'max:40', 'regex:/^[a-z_]+:[0-9a-f]{12}$/']]);

        return array_values(array_unique($data['keys']));
    }

    private function back(AiGenSession $session, array $more = []): JsonResponse
    {
        return response()->json(['data' => $more + ['review' => ReviewService::of($session), 'session' => $this->presenter->session($session)]]);
    }
}
